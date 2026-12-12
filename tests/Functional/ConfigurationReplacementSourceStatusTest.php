<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\ProgrammableHttpClient;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class ConfigurationReplacementSourceStatusTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'fleet';

    private const string OBJECT_NAME = 'Car';

    private const array FLEET_WITH_CAR_ON_THE_FAILING_SOURCE = [
        'mapName' => self::MAP_NAME,
        'objects' => [[
            'name' => self::OBJECT_NAME,
            'url' => 'https://api.example.com/failing-source',
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ]],
    ];

    private const array FLEET_WITH_CAR_ON_ANOTHER_SOURCE = [
        'mapName' => self::MAP_NAME,
        'objects' => [[
            'name' => self::OBJECT_NAME,
            'url' => 'https://api.example.com/working-source',
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ]],
    ];

    private const array FLEET_WITH_SIMULATED_CAR = [
        'mapName' => self::MAP_NAME,
        'objects' => [['name' => self::OBJECT_NAME, 'enable_sandbox' => true]],
    ];

    private const array CLOSED_FLEET_WITH_SIMULATED_CAR = [
        'mapName' => self::MAP_NAME,
        'time_ranges' => [[
            'days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            'startTime' => 'closed',
        ]],
        'objects' => [['name' => self::OBJECT_NAME, 'enable_sandbox' => true]],
    ];

    private const array STATES_BEFORE_THE_REPLACEMENT = [
        'object source type' => 'Source HTTP',
        'object source state' => 'Injoignable depuis 2 j',
        'object source state class' => 'source-state source-state-failing',
        'map header sources state' => "Sources\u{202F}: 1 source en échec",
        'map list sources state' => '1 source en échec',
    ];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testAdministrationImportThatTurnsTheObjectIntoASimulationForgetsTheFailureOfItsFormerSource(): void
    {
        $client = $this->createClientWhoseCarSourceFailsSinceTwoDays();

        $this->importThroughTheAdministration($client, [self::FLEET_WITH_SIMULATED_CAR]);

        $this->assertSame(
            [
                'object source type' => 'Simulation',
                'object source state' => 'Aucune position reçue',
                'object source state class' => 'source-state source-state-waiting',
                'map header sources state' => "Sources\u{202F}: aucune position reçue",
                'map list sources state' => 'Aucune position reçue',
            ],
            $this->readDisplayedSourceStates($client),
        );
    }

    public function testConsoleImportThatPointsTheObjectToAnotherSourceForgetsTheFailureOfItsFormerSource(): void
    {
        $client = $this->createClientWhoseCarSourceFailsSinceTwoDays();

        $this->importThroughTheConsole($client, [self::FLEET_WITH_CAR_ON_ANOTHER_SOURCE]);

        $this->assertSame(
            'https://api.example.com/working-source',
            $this->getDatabaseConnection()->fetchOne('SELECT url FROM geolocated_object_definition WHERE name = ?', [self::OBJECT_NAME]),
        );
        $this->assertSame(
            [
                'object source type' => 'Source HTTP',
                'object source state' => 'Aucune position reçue',
                'object source state class' => 'source-state source-state-waiting',
                'map header sources state' => "Sources\u{202F}: aucune position reçue",
                'map list sources state' => 'Aucune position reçue',
            ],
            $this->readDisplayedSourceStates($client),
        );
    }

    public function testBackupRestoreThatTurnsTheObjectIntoASimulationForgetsTheFailureOfItsFormerSource(): void
    {
        $client = $this->createClientWhoseCarSourceFailsSinceTwoDays();

        $this->restoreABackupThroughTheAdministration($client, [self::FLEET_WITH_SIMULATED_CAR]);

        $this->assertSame(
            [
                'object source type' => 'Simulation',
                'object source state' => 'Aucune position reçue',
                'object source state class' => 'source-state source-state-waiting',
                'map header sources state' => "Sources\u{202F}: aucune position reçue",
                'map list sources state' => 'Aucune position reçue',
            ],
            $this->readDisplayedSourceStates($client),
        );
    }

    public function testFailureOfTheFormerSourceIsNotShownAfterAVisitOfTheImportedMapWhileItIsClosed(): void
    {
        $client = $this->createClientWhoseCarSourceFailsSinceTwoDays();
        $this->importThroughTheAdministration($client, [self::CLOSED_FLEET_WITH_SIMULATED_CAR]);

        $publicPage = $this->createLiveComponent('MapLive', ['mapName' => self::MAP_NAME], $this->createVisitorClient($client));
        $this->assertFalse($publicPage->call('refreshMap')->component()->hasMarkers);

        $this->assertSame(
            [
                'object source type' => 'Simulation',
                'object source state' => 'Aucune position reçue',
                'object source state class' => 'source-state source-state-waiting',
                'map header sources state' => "Sources\u{202F}: aucune position reçue",
                'map list sources state' => 'Aucune position reçue',
            ],
            $this->readDisplayedSourceStates($client),
        );
    }

    private function createClientWhoseCarSourceFailsSinceTwoDays(): KernelBrowser
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_CAR_ON_THE_FAILING_SOURCE], keepKernelBetweenRequests: true);

        static::mockTime(new DateTimeImmutable('2026-03-10 10:00:00'));
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);
        $programmableHttpClient->respondWith(static fn (): MockResponse => new MockResponse('', ['error' => 'Host unreachable']));
        $this->createLiveComponent('MapLive', ['mapName' => self::MAP_NAME], $this->createVisitorClient($client))->call('refreshMap');

        static::mockTime(new DateTimeImmutable('2026-03-12 10:00:00'));
        $this->assertSame(self::STATES_BEFORE_THE_REPLACEMENT, $this->readDisplayedSourceStates($client));

        return $client;
    }

    private function createVisitorClient(KernelBrowser $client): KernelBrowser
    {
        $visitorClient = new KernelBrowser($client->getKernel());
        $visitorClient->disableReboot();

        return $visitorClient;
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function importThroughTheAdministration(KernelBrowser $client, array $pivotMapConfigurations): void
    {
        $crawler = $client->request('GET', '/admin/configuration');
        $importForm = $crawler->selectButton("Voir l'aperçu")->form();
        $configurationFileField = $importForm['configuration_import[configurationFile]'];
        $this->assertInstanceOf(FileFormField::class, $configurationFileField);
        $configurationFileField->upload($this->writeConfigurationFile($pivotMapConfigurations));
        $client->submit($importForm);
        self::assertResponseRedirects('/admin/configuration/import/preview');

        $previewCrawler = $client->followRedirect();
        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());
        self::assertResponseRedirects('/admin');
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function importThroughTheConsole(KernelBrowser $client, array $pivotMapConfigurations): void
    {
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);
        $commandOutput = new BufferedOutput();

        $exitCode = $application->run(
            new ArrayInput(['command' => 'app:configuration:import', 'file-path' => $this->writeConfigurationFile($pivotMapConfigurations)]),
            $commandOutput,
        );

        $this->assertSame(0, $exitCode, $commandOutput->fetch());
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function restoreABackupThroughTheAdministration(KernelBrowser $client, array $pivotMapConfigurations): void
    {
        $backupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $backupStore);
        $plainConfigurationJson = json_encode($pivotMapConfigurations, JSON_THROW_ON_ERROR);
        $backup = $backupStore->runExclusively(
            static fn (): ConfigurationBackup => $backupStore->write($plainConfigurationJson, ConfigurationBackupReason::Manual, count($pivotMapConfigurations)),
        );

        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());
        self::assertResponseRedirects('/admin/backups');
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function writeConfigurationFile(array $pivotMapConfigurations): string
    {
        $uploadDirectory = $this->getTemporarySqliteDirectory() . '/uploads';
        if (!is_dir($uploadDirectory)) {
            mkdir($uploadDirectory);
        }

        $filePath = $uploadDirectory . '/' . uniqid('configuration_', true) . '.json';
        file_put_contents($filePath, json_encode($pivotMapConfigurations, JSON_THROW_ON_ERROR));

        return $filePath;
    }

    /**
     * @return array<string, string>
     */
    private function readDisplayedSourceStates(KernelBrowser $client): array
    {
        $objectsCrawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId(self::MAP_NAME) . '/objects');
        self::assertResponseIsSuccessful();
        $objectRow = $objectsCrawler->filter('ol[data-geolocated-object-list] li')->reduce(
            static fn (Crawler $candidate): bool => $candidate->filter('[data-geolocated-object-name]')->text() === self::OBJECT_NAME,
        );
        $this->assertCount(1, $objectRow);
        $objectSourceState = $objectRow->filter('[data-geolocated-object-source-state]');

        $mapListCrawler = $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $mapRow = $mapListCrawler->filter('tbody tr')->reduce(
            static fn (Crawler $row): bool => $row->filter('th .map-list-name')->text() === self::MAP_NAME,
        );
        $this->assertCount(1, $mapRow);

        return [
            'object source type' => $objectRow->filter('[data-geolocated-object-source-type]')->text(),
            'object source state' => $objectSourceState->text(),
            'object source state class' => (string) $objectSourceState->attr('class'),
            'map header sources state' => $objectsCrawler->filter('.map-sheet-title [data-map-sources-state]')->text(),
            'map list sources state' => $mapRow->filter('[data-map-sources-state]')->text(),
        ];
    }
}
