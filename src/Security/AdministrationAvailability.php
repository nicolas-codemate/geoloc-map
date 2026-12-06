<?php

declare(strict_types=1);

namespace App\Security;

use App\Enum\ConfigurationSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AdministrationAvailability
{
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_SOURCE')]
        private string $configuredSourceValue,
        private AdministratorPasswordHash $administratorPasswordHash,
    ) {
    }

    /**
     * A malformed hash also disables the administration: the request side never runs the startup check.
     */
    public function isEnabled(): bool
    {
        return match (ConfigurationSource::fromEnvironmentValue($this->configuredSourceValue)) {
            ConfigurationSource::Json => false,
            ConfigurationSource::Database => $this->administratorPasswordHash->isConfigured()
                && $this->administratorPasswordHash->isRecognized(),
        };
    }
}
