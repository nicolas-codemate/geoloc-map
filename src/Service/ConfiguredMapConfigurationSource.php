<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationStorageMode;
use App\Model\ManualClosure;
use Closure;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Resolves the configured storage mode at runtime: the locator leaves the database source unbuilt in json mode, so no SQLite file is opened.
 * In database mode without a usable encryption key, no map is served and the database source stays unbuilt: an encryption client built
 * without a key would keep that empty key until the worker restarts.
 */
#[AsAlias(MapConfigurationSourceInterface::class)]
final readonly class ConfiguredMapConfigurationSource implements MapConfigurationSourceInterface
{
    /**
     * @param Closure(): DatabaseConfigurationStateResolver $databaseConfigurationStateResolverProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireLocator([JsonMapConfigurationSource::class, DatabaseMapConfigurationSource::class, EmptyMapConfigurationSource::class])]
        private ContainerInterface $mapConfigurationSources,
        #[AutowireServiceClosure(DatabaseConfigurationStateResolver::class)]
        private Closure $databaseConfigurationStateResolverProvider,
    ) {
    }

    public function findByMapName(string $mapName): ?array
    {
        return $this->activeSource()->findByMapName($mapName);
    }

    public function findAll(): array
    {
        return $this->activeSource()->findAll();
    }

    public function hasMapNamed(string $mapName): bool
    {
        return $this->activeSource()->hasMapNamed($mapName);
    }

    public function findManualClosureByMapName(string $mapName): ?ManualClosure
    {
        return $this->activeSource()->findManualClosureByMapName($mapName);
    }

    public function findSourceRevisionsByMapName(string $mapName): array
    {
        return $this->activeSource()->findSourceRevisionsByMapName($mapName);
    }

    public function isFrozenUntilRestart(): bool
    {
        return $this->activeSource()->isFrozenUntilRestart();
    }

    private function activeSource(): MapConfigurationSourceInterface
    {
        $activeSourceServiceId = match ($this->configuredStorageMode->resolve()) {
            ConfigurationStorageMode::Json => JsonMapConfigurationSource::class,
            ConfigurationStorageMode::Database => $this->findDatabaseModeSourceServiceId(),
        };

        $activeSource = $this->mapConfigurationSources->get($activeSourceServiceId);
        assert($activeSource instanceof MapConfigurationSourceInterface);

        return $activeSource;
    }

    private function findDatabaseModeSourceServiceId(): string
    {
        $hasUsableEncryptionKey = ($this->databaseConfigurationStateResolverProvider)()->hasUsableEncryptionKey();

        return $hasUsableEncryptionKey ? DatabaseMapConfigurationSource::class : EmptyMapConfigurationSource::class;
    }
}
