<?php

declare(strict_types=1);

namespace App\Enum;

use App\Exception\InvalidConfigurationStorageModeException;

enum ConfigurationStorageMode: string
{
    case Json = 'json';
    case Database = 'database';

    public static function fromEnvironmentValue(string $environmentValue): self
    {
        return self::tryFrom($environmentValue) ?? throw new InvalidConfigurationStorageModeException($environmentValue);
    }

    public function storesConfigurationInDatabase(): bool
    {
        return match ($this) {
            self::Json => false,
            self::Database => true,
        };
    }
}
