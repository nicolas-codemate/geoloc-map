<?php

declare(strict_types=1);

namespace App\Security;

use App\Enum\ConfigurationStorageMode;
use App\Enum\DatabaseConfigurationState;
use App\Service\ConfiguredStorageMode;
use App\Service\DatabaseConfigurationStateResolver;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

final readonly class AdministrationAvailability
{
    /**
     * @param Closure(): DatabaseConfigurationStateResolver $databaseConfigurationStateResolverProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(DatabaseConfigurationStateResolver::class)]
        private Closure $databaseConfigurationStateResolverProvider,
    ) {
    }

    /**
     * A malformed key file or hash also disables the administration: the request side never runs the startup check.
     */
    public function isEnabled(): bool
    {
        return match ($this->configuredStorageMode->resolve()) {
            ConfigurationStorageMode::Json => false,
            ConfigurationStorageMode::Database => $this->isDatabaseModeConfigured(),
        };
    }

    private function isDatabaseModeConfigured(): bool
    {
        return match (($this->databaseConfigurationStateResolverProvider)()->resolve()) {
            DatabaseConfigurationState::Configured => true,
            DatabaseConfigurationState::PasswordHashMissingWithKeyVariable,
            DatabaseConfigurationState::PasswordHashMissingWithKeyFile,
            DatabaseConfigurationState::EncryptionKeyMissing,
            DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing => false,
        };
    }
}
