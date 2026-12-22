<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationWarningLogger;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Connection;
use ReflectionObject;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

class DatabaseModeMapReadingMemoryTest extends WebTestCase
{
    use DeliveryVanMapTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-0c6e1d';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testTheWorkerKeepsNothingOfAMapRenamedThenDeletedFromTheAdministration(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY, 'fleet')],
            keepKernelBetweenRequests: true,
        );
        $builder = static::getContainer()->get(MapConfigBuilder::class);
        $this->assertInstanceOf(MapConfigBuilder::class, $builder);

        $client->request('GET', '/fleet');
        self::assertResponseIsSuccessful();
        $this->assertSame([], $this->readEntriesKeptByTheService($builder));

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $editForm = $crawler->selectButton('Enregistrer')->form(['map_settings[name]' => 'renamed']);
        $editForm['map_settings[renameConfirmed]']->tick();
        $client->submit($editForm);
        self::assertResponseStatusCodeSame(303);
        $client->request('GET', '/renamed');
        self::assertResponseIsSuccessful();

        $this->assertSame([], $this->readEntriesKeptByTheService($builder));

        $crawler = $client->request('GET', '/admin/maps/renamed/delete');
        $client->submit($crawler->selectButton('Supprimer la carte')->form());
        self::assertResponseRedirects('/admin');
        $client->request('GET', '/renamed');
        self::assertResponseStatusCodeSame(404);

        $this->assertSame([], $this->readEntriesKeptByTheService($builder));
    }

    public function testAFaultyMapWritesItsWarningOnceOnTheChannelWrittenAtOnceInProduction(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY, 'fleet')],
            keepKernelBetweenRequests: true,
        );
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE map_definition SET refresh_interval = 1500');
        $mapConfigurationLogger = new BufferingLogger();
        static::getContainer()->set('monolog.logger.map_configuration', $mapConfigurationLogger);

        $client->request('GET', '/fleet');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/fleet');
        self::assertResponseIsSuccessful();

        $logs = $mapConfigurationLogger->cleanLogs();
        $this->assertCount(1, $logs);
        $this->assertStringStartsWith('Map "fleet": configuration warning: ', $logs[0][1]);
        $this->assertStringContainsString('refresh_interval', $logs[0][1]);
        $this->assertStringContainsString('1500 ms', $logs[0][1]);

        $warningLogger = static::getContainer()->get(MapConfigurationWarningLogger::class);
        $this->assertInstanceOf(MapConfigurationWarningLogger::class, $warningLogger);
        $entriesKeptByTheWarningLogger = $this->readEntriesKeptByTheService($warningLogger);
        $this->assertCount(1, $entriesKeptByTheWarningLogger);
        $this->assertStringNotContainsString('1500 ms', serialize($entriesKeptByTheWarningLogger));
    }

    /**
     * Every array the service holds between two requests, whatever the name of its property.
     *
     * @return array<int|string, mixed>
     */
    private function readEntriesKeptByTheService(object $service): array
    {
        $entriesKeptByTheService = [];
        foreach ((new ReflectionObject($service))->getProperties() as $property) {
            $propertyValue = $property->getValue($service);
            if (is_array($propertyValue)) {
                $entriesKeptByTheService += $propertyValue;
            }
        }

        return $entriesKeptByTheService;
    }
}
