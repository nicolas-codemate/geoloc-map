<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\InvalidConfigurationStorageModeException;
use App\Service\ConfiguredStorageMode;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Called first by each command of the database: past it, the json mode would open the base or read the encryption key.
 */
final readonly class DatabaseModeRequirement
{
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
    ) {
    }

    /**
     * True once the refusal is printed: the command then exits with 1.
     */
    public function refuses(SymfonyStyle $io, string $jsonModeRefusal): bool
    {
        try {
            $configurationStorageMode = $this->configuredStorageMode->resolve();
        } catch (InvalidConfigurationStorageModeException $exception) {
            CommandOutput::writeErrorLine($io, $exception->getMessage());

            return true;
        }

        if ($configurationStorageMode->storesConfigurationInDatabase()) {
            return false;
        }

        CommandOutput::writeErrorLine($io, $jsonModeRefusal);

        return true;
    }
}
