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

    public function hasMapNamed(string $mapName): bool;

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

    /**
     * True when no map can change before the worker restarts, so a map read once can be kept for the next requests.
     */
    public function isFrozenUntilRestart(): bool;
}
