<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\ManualClosure;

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

    /**
     * Always null in json mode: a manual closure only exists in the database.
     */
    public function findManualClosureByMapName(string $mapName): ?ManualClosure;

    /**
     * Always empty in json mode: a source revision only exists in the database.
     *
     * @return array<string, string> source revision keyed by object name
     */
    public function findSourceRevisionsByMapName(string $mapName): array;
}
