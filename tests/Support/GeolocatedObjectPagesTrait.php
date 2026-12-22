<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * For WebTestCase classes that also use TemporarySqliteDatabaseTrait.
 */
trait GeolocatedObjectPagesTrait
{
    private function newObjectUrl(string $mapName): string
    {
        return '/admin/maps/' . $mapName . '/objects/new';
    }

    private function editObjectUrl(string $mapName, string $objectName): string
    {
        return '/admin/maps/' . $mapName . '/objects/' . $this->fetchObjectId($objectName) . '/edit';
    }

    /**
     * @return list<array{string, int}>
     */
    private function fetchStoredNamesAndPositions(): array
    {
        $rows = $this->getDatabaseConnection()->fetchAllNumeric('SELECT name, position FROM geolocated_object_definition ORDER BY position');

        return array_map(static fn (array $row): array => [(string) $row[0], (int) $row[1]], $rows);
    }
}
