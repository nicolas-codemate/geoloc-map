<?php

declare(strict_types=1);

namespace App\Enum;

use App\Exception\InvalidConfigurationSourceException;

enum ConfigurationSource: string
{
    case Json = 'json';
    case Database = 'database';

    public static function fromEnvironmentValue(string $environmentValue): self
    {
        return self::tryFrom($environmentValue) ?? throw new InvalidConfigurationSourceException($environmentValue);
    }
}
