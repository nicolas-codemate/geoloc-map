<?php

declare(strict_types=1);

namespace App\Security;

use App\Enum\ConfigurationStorageMode;
use App\Service\ConfiguredStorageMode;

final readonly class AdministrationAvailability
{
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        private AdministratorPasswordHash $administratorPasswordHash,
    ) {
    }

    /**
     * A malformed hash also disables the administration: the request side never runs the startup check.
     */
    public function isEnabled(): bool
    {
        return match ($this->configuredStorageMode->resolve()) {
            ConfigurationStorageMode::Json => false,
            ConfigurationStorageMode::Database => $this->administratorPasswordHash->isRecognized(),
        };
    }
}
