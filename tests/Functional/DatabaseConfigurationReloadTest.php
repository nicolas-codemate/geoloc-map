<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Model\MapConfig;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\LivePropsExtractionTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class DatabaseConfigurationReloadTest extends WebTestCase
{
    use LivePropsExtractionTrait;
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testDatabaseChangeShowsAtTheNextRequestOfTheSameKernel(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $client = static::createClient();
        $client->disableReboot();
        $this->createDatabaseSchema($client->getKernel());
        $this->persistMapFromTheTestFixture('test_map_always_open');

        $crawler = $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $this->extractLiveProps($crawler)['customMessage']);

        $this->getDatabaseConnection()->executeStatement(
            'UPDATE map_definition SET custom_message = ? WHERE name = ?',
            ['Message modifié en base sans redémarrage', 'test_map_always_open'],
        );

        $crawler = $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
        $this->assertSame('Message modifié en base sans redémarrage', $this->extractLiveProps($crawler)['customMessage']);
    }

    private function persistMapFromTheTestFixture(string $mapName): void
    {
        $pivotMapConfiguration = static::getContainer()->get(JsonMapConfigurationSource::class)->findByMapName($mapName);
        $this->assertNotNull($pivotMapConfiguration);

        $this->storeMapConfigurations([$pivotMapConfiguration]);
    }
}
