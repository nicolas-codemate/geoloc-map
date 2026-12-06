<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Model\MapConfig;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapDefinitionConverter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class DatabaseConfigurationReloadTest extends WebTestCase
{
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

        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement(
            'UPDATE map_definition SET custom_message = ? WHERE name = ?',
            ['Message modifié en base sans redémarrage', 'test_map_always_open'],
        );

        $crawler = $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
        $this->assertSame('Message modifié en base sans redémarrage', $this->extractLiveProps($crawler)['customMessage']);
    }

    private function persistMapFromTheTestFixture(string $mapName): void
    {
        $container = static::getContainer();
        $pivotMapConfiguration = $container->get(JsonMapConfigurationSource::class)->findByMapName($mapName);
        $this->assertNotNull($pivotMapConfiguration);

        $mapDefinition = $container->get(MapDefinitionConverter::class)->toMapDefinition(
            $pivotMapConfiguration,
            new DateTimeImmutable('2026-12-06 10:00:00'),
        );
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($mapDefinition);
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * @return array<string, mixed>
     */
    private function extractLiveProps(Crawler $crawler): array
    {
        $liveComponent = $crawler->filter('[data-live-props-value]');
        $this->assertCount(1, $liveComponent, 'Expected exactly one LiveComponent');

        $propsJson = $liveComponent->attr('data-live-props-value');
        $this->assertNotNull($propsJson, 'data-live-props-value should not be null');

        $props = json_decode($propsJson, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($props);

        return $props;
    }
}
