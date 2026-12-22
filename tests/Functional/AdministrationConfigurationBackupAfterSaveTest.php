<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\ConfigurationBackupStore;
use App\Service\DatabaseMapConfigurationSource;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;

class AdministrationConfigurationBackupAfterSaveTest extends WebTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use ClockSensitiveTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string BACKUP_FAILED_WARNING = "Les modifications sont enregistrées, mais la sauvegarde automatique a échoué : l'erreur est journalisée.";

    private const string SAVE_TIME_RULES_BUTTON_LABEL = 'Enregistrer les règles horaires';

    private const string MAP_DELETE_BUTTON_LABEL = 'Supprimer la carte';

    private const string OBJECT_DELETE_BUTTON_LABEL = 'Supprimer définitivement';

    private const array FLEET_WITH_TWO_OBJECTS = [
        'mapName' => 'fleet',
        'objects' => [
            ['name' => 'Truck', 'enable_sandbox' => true],
            ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['apikey' => 'secret'], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
        ],
    ];

    private const array DEPOT_WITHOUT_OBJECT = ['mapName' => 'depot'];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testChangingOneTimeRuleWritesOneBackupAndSavingItUnchangedWritesNone(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::DEPOT_WITHOUT_OBJECT]);

        $crawler = $client->request('GET', $this->timeRulesUrl('depot'));
        $this->submitTimeRules($client, $crawler, [['weekdays' => ['Sunday'], 'mode' => 'open_all_day']]);

        self::assertResponseStatusCodeSame(303);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertStringContainsString('-modification-1maps.json.enc', $backupFileNames[0]);

        $reopenedCrawler = $client->followRedirect();
        $this->assertCount(0, $reopenedCrawler->filter('p[role="alert"]'));
        $this->submitTimeRules($client, $reopenedCrawler, $this->readSubmittedTimeRules($reopenedCrawler));

        self::assertResponseStatusCodeSame(303);
        $this->assertSame($backupFileNames, $this->findBackupFileNames());
        $savedAgainCrawler = $client->followRedirect();
        $this->assertStringContainsString('Les règles horaires de la carte « depot » ont été enregistrées.', $savedAgainCrawler->filter('p[role="status"]')->text());
        $this->assertCount(0, $savedAgainCrawler->filter('p[role="alert"]'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function administrationSaveProvider(): iterable
    {
        yield 'map creation' => ['createMap', 'modification'];
        yield 'map edit' => ['editMap', 'modification'];
        yield 'object creation' => ['createObject', 'modification'];
        yield 'object edit' => ['editObject', 'modification'];
        yield 'object deletion' => ['deleteObject', 'modification'];
    }

    #[DataProvider('administrationSaveProvider')]
    public function testEachAdministrationSaveWritesExactlyOneBackup(string $saveMethodName, string $expectedReasonSlug): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_TWO_OBJECTS, self::DEPOT_WITHOUT_OBJECT]);
        $this->assertSame([], $this->findBackupFileNames());

        $this->{$saveMethodName}($client);

        self::assertResponseStatusCodeSame(303);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertStringContainsString('-' . $expectedReasonSlug . '-', $backupFileNames[0]);
        $redirectedCrawler = $client->followRedirect();
        $this->assertCount(1, $redirectedCrawler->filter('p[role="status"]'));
        $this->assertCount(0, $redirectedCrawler->filter('p[role="alert"]'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function administrationChangeBackedUpBeforeProvider(): iterable
    {
        yield 'deletion of one map among several' => ['deleteMap', 'before-deletion', 'modification'];
        yield 'import confirmation' => ['confirmImport', 'before-import', 'import'];
    }

    #[DataProvider('administrationChangeBackedUpBeforeProvider')]
    public function testImportAndMapDeletionWriteOneBackupBeforeTheChangeAndOneAfter(string $saveMethodName, string $expectedBeforeReasonSlug, string $expectedAfterReasonSlug): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_TWO_OBJECTS, self::DEPOT_WITHOUT_OBJECT]);
        $this->assertSame([], $this->findBackupFileNames());

        $this->{$saveMethodName}($client);

        self::assertResponseStatusCodeSame(303);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(2, $backupFileNames);
        $this->assertStringContainsString('-' . $expectedBeforeReasonSlug . '-2maps', $backupFileNames[0]);
        $this->assertStringContainsString('-' . $expectedAfterReasonSlug . '-1maps', $backupFileNames[1]);
        $redirectedCrawler = $client->followRedirect();
        $this->assertCount(1, $redirectedCrawler->filter('p[role="status"]'));
        $this->assertCount(0, $redirectedCrawler->filter('p[role="alert"]'));
    }

    public function testBackupThatCannotBeWrittenShowsAWarningAndKeepsTheSave(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::DEPOT_WITHOUT_OBJECT]);
        touch($this->getTemporarySqliteDirectory() . '/backups');

        $crawler = $client->request('GET', $this->timeRulesUrl('depot'));
        $this->submitTimeRules($client, $crawler, [['weekdays' => ['Sunday'], 'mode' => 'open_all_day']]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([['days' => ['Sunday'], 'startTime' => 'open']], $this->fetchStoredTimeRules('depot'));
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame(self::BACKUP_FAILED_WARNING, $redirectedCrawler->filter('p[role="alert"]')->text());
        $this->assertSame('Les règles horaires de la carte « depot » ont été enregistrées.', $redirectedCrawler->filter('p[role="status"]')->text());
    }

    #[Group('slow')]
    public function testSaveWhileAnotherProcessHoldsTheBackupLockKeepsTheSaveAndShowsAWarningAfterTheMaximumWait(): void
    {
        $clock = static::mockTime();
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_TWO_OBJECTS]);
        $backupsDirectory = $this->getTemporarySqliteDirectory() . '/backups';
        mkdir($backupsDirectory, 0o700);
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($backupsDirectory, ConfigurationBackupStore::CONFIGURATION_BACKUP_LOCK_NAME);

        try {
            $startedAt = $clock->now();
            $this->submitMapEditForm($client, 'fleet', ['defaultZoomLevel' => '15']);
        } finally {
            $lockHolderProcess->stop(0);
        }

        self::assertResponseStatusCodeSame(303);
        $this->assertEquals($startedAt->modify('+5 seconds'), $clock->now());
        $this->assertSame(15, (int) $this->getDatabaseConnection()->fetchOne('SELECT default_zoom_level FROM map_definition WHERE name = ?', ['fleet']));
        $this->assertSame([], $this->findBackupFileNames());
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame(self::BACKUP_FAILED_WARNING, $redirectedCrawler->filter('p[role="alert"]')->text());
    }

    public function testConfigurationThatCannotBeExportedShowsAWarningAndKeepsTheSave(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_TWO_OBJECTS]);
        $this->alterStoredQueryParameters('Van');

        $this->submitMapEditForm($client, 'fleet', ['defaultZoomLevel' => '15']);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(15, (int) $this->getDatabaseConnection()->fetchOne('SELECT default_zoom_level FROM map_definition WHERE name = ?', ['fleet']));
        $this->assertSame([], $this->findBackupFileNames());
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame(self::BACKUP_FAILED_WARNING, $redirectedCrawler->filter('p[role="alert"]')->text());
        $this->assertSame('La carte « fleet » a été modifiée.', $redirectedCrawler->filter('p[role="status"]')->text());
    }

    public function testDeletingTheLastMapWritesOnlyTheBackupBeforeTheDeletionAndShowsNoWarning(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::DEPOT_WITHOUT_OBJECT]);

        $crawler = $client->request('GET', '/admin/maps/depot/delete');
        $client->submit($crawler->selectButton(self::MAP_DELETE_BUTTON_LABEL)->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(0, $this->countRows('map_definition'));
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertStringContainsString('-before-deletion-1maps', $backupFileNames[0]);
        $redirectedCrawler = $client->followRedirect();
        $this->assertCount(0, $redirectedCrawler->filter('p[role="alert"]'));
    }

    public function testRefusedSaveWritesNoBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::DEPOT_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->timeRulesUrl('depot'));
        $form = $crawler->selectButton(self::SAVE_TIME_RULES_BUTTON_LABEL)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['time_rules']['timeRules'] = [['weekdays' => ['Sunday'], 'mode' => 'open_all_day']];
        unset($phpValues['time_rules']['_token']);

        $client->request('POST', $form->getUri(), $phpValues);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([], $this->fetchStoredTimeRules('depot'));
        $this->assertSame([], $this->findBackupFileNames());
    }

    public function testSaveRefusedBecauseThePageIsStaleWritesNoBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::DEPOT_WITHOUT_OBJECT]);
        $firstPageCrawler = $client->request('GET', $this->timeRulesUrl('depot'));
        $stalePageCrawler = $client->request('GET', $this->timeRulesUrl('depot'));
        $this->submitTimeRules($client, $firstPageCrawler, [['weekdays' => ['Sunday'], 'mode' => 'open_all_day']]);
        self::assertResponseStatusCodeSame(303);
        $backupFileNamesAfterFirstSave = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNamesAfterFirstSave);

        $this->submitTimeRules($client, $stalePageCrawler, [['weekdays' => ['Saturday'], 'mode' => 'closed_all_day']]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame($backupFileNamesAfterFirstSave, $this->findBackupFileNames());
    }

    private function createMap(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/admin/maps/new');
        $client->submit($crawler->selectButton('Créer la carte')->form([
            'map_settings[name]' => 'new_map',
            'map_settings[defaultLatitude]' => '48.8575',
            'map_settings[defaultLongitude]' => '2.3514',
            'map_settings[defaultZoomLevel]' => '12',
            'map_settings[refreshIntervalInSeconds]' => '5',
        ]));
    }

    private function editMap(KernelBrowser $client): void
    {
        $this->submitMapEditForm($client, 'fleet', ['defaultZoomLevel' => '15']);
    }

    private function deleteMap(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/admin/maps/depot/delete');
        $client->submit($crawler->selectButton(self::MAP_DELETE_BUTTON_LABEL)->form());
    }

    private function createObject(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/admin/maps/fleet/objects/new');
        $this->submitGeolocatedObjectForm($client, $crawler, "Créer l'objet", ['name' => 'Bike', 'sourceType' => 'sandbox']);
    }

    private function editObject(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', $this->geolocatedObjectUrl('fleet', 'Truck') . '/edit');
        $this->submitGeolocatedObjectForm($client, $crawler, "Enregistrer l'objet", ['name' => 'Big truck']);
    }

    private function deleteObject(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', $this->geolocatedObjectUrl('fleet', 'Van') . '/delete');
        $client->submit($crawler->selectButton(self::OBJECT_DELETE_BUTTON_LABEL)->form());
    }

    private function confirmImport(KernelBrowser $client): void
    {
        $importedFilePath = $this->getTemporarySqliteDirectory() . '/imported-configuration.json';
        $importedMapWithoutWarning = [
            'mapName' => 'imported_map',
            'default_latitude' => 48.85,
            'default_longitude' => 2.35,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'last_known_position_max_age' => 600,
            'objects' => [],
        ];
        file_put_contents($importedFilePath, json_encode([$importedMapWithoutWarning], JSON_THROW_ON_ERROR));

        $crawler = $client->request('GET', '/admin/configuration');
        $importForm = $crawler->selectButton("Voir l'aperçu")->form();
        $configurationFileField = $importForm['configuration_import[configurationFile]'];
        $this->assertInstanceOf(FileFormField::class, $configurationFileField);
        $configurationFileField->upload($importedFilePath);
        $client->submit($importForm);
        $previewCrawler = $client->followRedirect();

        $client->submit($previewCrawler->selectButton('Remplacer la configuration')->form());
    }

    /**
     * @param array<string, string> $changedValues
     */
    private function submitMapEditForm(KernelBrowser $client, string $mapName, array $changedValues): void
    {
        $crawler = $client->request('GET', '/admin/maps/' . $mapName . '/edit');

        $prefixedValues = [];
        foreach ($changedValues as $fieldName => $value) {
            $prefixedValues['map_settings[' . $fieldName . ']'] = $value;
        }

        $client->submit($crawler->selectButton('Enregistrer')->form($prefixedValues));
    }

    /**
     * @param array<string, mixed> $fieldValues
     */
    private function submitGeolocatedObjectForm(KernelBrowser $client, Crawler $crawler, string $buttonLabel, array $fieldValues): void
    {
        $form = $crawler->selectButton($buttonLabel)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['geolocated_object'] = [...$phpValues['geolocated_object'], ...$fieldValues];

        $client->request('POST', $form->getUri(), $phpValues);
    }

    /**
     * @param array<int|string, array<string, mixed>> $timeRules
     */
    private function submitTimeRules(KernelBrowser $client, Crawler $crawler, array $timeRules): void
    {
        $form = $crawler->selectButton(self::SAVE_TIME_RULES_BUTTON_LABEL)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['time_rules']['timeRules'] = $timeRules;

        $client->request('POST', $form->getUri(), $phpValues);
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    private function readSubmittedTimeRules(Crawler $crawler): array
    {
        $phpValues = $crawler->selectButton(self::SAVE_TIME_RULES_BUTTON_LABEL)->form()->getPhpValues();

        return array_filter(
            $phpValues['time_rules']['timeRules'] ?? [],
            static fn (int|string $ruleKey): bool => '__rule__' !== $ruleKey,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchStoredTimeRules(string $mapName): array
    {
        $mapConfiguration = static::getContainer()->get(DatabaseMapConfigurationSource::class)->findByMapName($mapName);
        $this->assertIsArray($mapConfiguration);

        return $mapConfiguration['time_ranges'] ?? [];
    }

    private function timeRulesUrl(string $mapName): string
    {
        return '/admin/maps/' . $mapName . '/time-rules';
    }

    private function geolocatedObjectUrl(string $mapName, string $objectName): string
    {
        $objectId = (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [$objectName]);

        return '/admin/maps/' . $mapName . '/objects/' . $objectId;
    }
}
