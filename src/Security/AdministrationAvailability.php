<?php

declare(strict_types=1);

namespace App\Security;

use App\Enum\ConfigurationStorageMode;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AdministrationAvailability
{
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]
        private string $configuredStorageModeValue,
        private AdministratorPasswordHash $administratorPasswordHash,
    ) {
    }

    /**
     * A malformed hash also disables the administration: the request side never runs the startup check.
     */
    public function isEnabled(): bool
    {
        return match (ConfigurationStorageMode::fromEnvironmentValue($this->configuredStorageModeValue)) {
            ConfigurationStorageMode::Json => false,
            ConfigurationStorageMode::Database => $this->administratorPasswordHash->isRecognized(),
        };
    }
}
