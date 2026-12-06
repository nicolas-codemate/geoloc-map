<?php

declare(strict_types=1);

namespace App\Service;

interface MapConfigurationSourceInterface
{
    /**
     * @return array<string, mixed>|null map configuration in pivot format (one entry of GEOLOC_OBJECTS)
     */
    public function findByMapName(string $mapName): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(): array;
}
