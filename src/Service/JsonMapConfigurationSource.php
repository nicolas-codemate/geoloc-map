<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\ManualClosure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class JsonMapConfigurationSource implements MapConfigurationSourceInterface, RawMapConfigurationReaderInterface
{
    /**
     * @param array<int|string, mixed> $mapConfigurations
     */
    public function __construct(
        #[Autowire(param: 'geoloc_objects')]
        private array $mapConfigurations,
    ) {
    }

    public function findByMapName(string $mapName): ?array
    {
        return array_find(
            $this->mapConfigurations,
            static fn(mixed $mapConfiguration) => is_array($mapConfiguration)
                && isset($mapConfiguration['mapName'])
                && $mapConfiguration['mapName'] === $mapName,
        );
    }

    public function findAll(): array
    {
        return array_values(array_filter($this->mapConfigurations, is_array(...)));
    }

    public function hasMapNamed(string $mapName): bool
    {
        return null !== $this->findByMapName($mapName);
    }

    public function findManualClosureByMapName(string $mapName): ?ManualClosure
    {
        return null;
    }

    public function findSourceRevisionsByMapName(string $mapName): array
    {
        return [];
    }

    public function isFrozenUntilRestart(): bool
    {
        return true;
    }

    public function readDecodedConfiguration(): array
    {
        return $this->mapConfigurations;
    }
}
