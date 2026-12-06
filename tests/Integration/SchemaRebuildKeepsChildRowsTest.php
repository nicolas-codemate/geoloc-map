<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\MapDefinition;
use App\Enum\TimeRuleMode;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Replays the table rebuild DBAL runs for many ALTER TABLE on SQLite.
 */
class SchemaRebuildKeepsChildRowsTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
        $this->createDatabaseSchema(self::bootKernel());
        $this->persistMapWithOneTimeRuleAndOneGeolocatedObject();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testRebuildingTheMapTableWithTheSchemaMigrationFlagKeepsChildRows(): void
    {
        self::ensureKernelShutdown();
        $this->setSchemaMigrationFlag(true);
        self::bootKernel();

        $this->rebuildMapDefinitionTable();

        $this->assertSame(1, $this->countRows('map_definition'));
        $this->assertSame(1, $this->countRows('time_rule_definition'));
        $this->assertSame(1, $this->countRows('geolocated_object_definition'));
    }

    public function testRebuildingTheMapTableWithoutTheSchemaMigrationFlagDeletesChildRows(): void
    {
        $this->rebuildMapDefinitionTable();

        $this->assertSame(1, $this->countRows('map_definition'));
        $this->assertSame(0, $this->countRows('time_rule_definition'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    private function persistMapWithOneTimeRuleAndOneGeolocatedObject(): void
    {
        $mapDefinition = new MapDefinition('delivery_van', 48.8575, 2.3514, 12, 5000, null, new DateTimeImmutable('2026-12-06 10:30:00'));
        $mapDefinition->appendTimeRule(['Monday'], TimeRuleMode::OpenAllDay, []);
        $mapDefinition->appendGeolocatedObject('Sandbox truck', null, null, null, null, true);

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($mapDefinition);
        $entityManager->flush();
    }

    private function rebuildMapDefinitionTable(): void
    {
        $connection = $this->getConnection();
        $connection->executeStatement('CREATE TABLE map_definition_rebuilt (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(255) NOT NULL, default_latitude DOUBLE PRECISION NOT NULL, default_longitude DOUBLE PRECISION NOT NULL, default_zoom_level INTEGER NOT NULL, refresh_interval INTEGER NOT NULL, custom_message CLOB DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)');
        $connection->executeStatement('INSERT INTO map_definition_rebuilt SELECT * FROM map_definition');
        $connection->executeStatement('DROP TABLE map_definition');
        $connection->executeStatement('ALTER TABLE map_definition_rebuilt RENAME TO map_definition');
    }

    private function countRows(string $tableName): int
    {
        return (int) $this->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $tableName);
    }

    private function getConnection(): Connection
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
