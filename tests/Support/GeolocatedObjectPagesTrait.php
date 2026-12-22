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
}
