<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\ConfigurationStorageMode;
use InvalidArgumentException;

class InvalidConfigurationStorageModeException extends InvalidArgumentException implements ConfigurationErrorInterface
{
    public function __construct(string $invalidValue)
    {
        $acceptedValues = array_map(
            static fn(ConfigurationStorageMode $configurationStorageMode): string => $configurationStorageMode->value,
            ConfigurationStorageMode::cases(),
        );

        parent::__construct(sprintf(
            'Invalid value "%s" for GEOLOC_CONFIG_STORAGE. Accepted values: %s.',
            $invalidValue,
            implode(', ', $acceptedValues),
        ));
    }
}
