<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\ConfigurationSource;
use InvalidArgumentException;

class InvalidConfigurationSourceException extends InvalidArgumentException
{
    public function __construct(string $invalidValue)
    {
        $acceptedValues = array_map(
            static fn(ConfigurationSource $configurationSource): string => $configurationSource->value,
            ConfigurationSource::cases(),
        );

        parent::__construct(sprintf(
            'Invalid value "%s" for GEOLOC_CONFIG_STORAGE. Accepted values: %s.',
            $invalidValue,
            implode(', ', $acceptedValues),
        ));
    }
}
