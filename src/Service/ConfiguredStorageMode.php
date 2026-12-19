<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationStorageMode;
use App\Exception\InvalidConfigurationStorageModeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ConfiguredStorageMode
{
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]
        private string $configuredStorageModeValue,
    ) {
    }

    /**
     * @throws InvalidConfigurationStorageModeException
     */
    public function resolve(): ConfigurationStorageMode
    {
        return ConfigurationStorageMode::fromEnvironmentValue($this->configuredStorageModeValue);
    }
}
