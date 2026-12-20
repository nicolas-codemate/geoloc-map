<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\ManualClosure;

/**
 * The source of database mode while there is no usable encryption key: no map is served, and nothing reads the base nor builds the encryption client.
 */
final readonly class EmptyMapConfigurationSource implements MapConfigurationSourceInterface
{
    public function findByMapName(string $mapName): ?array
    {
        return null;
    }

    public function findAll(): array
    {
        return [];
    }

    public function hasMapNamed(string $mapName): bool
    {
        return false;
    }

    public function findManualClosureByMapName(string $mapName): ?ManualClosure
    {
        return null;
    }

    public function findSourceRevisionsByMapName(string $mapName): array
    {
        return [];
    }

    /**
     * A key can be written while the workers run.
     */
    public function isFrozenUntilRestart(): bool
    {
        return false;
    }
}
