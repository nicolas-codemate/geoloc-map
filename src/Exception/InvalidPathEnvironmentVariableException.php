<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\DependencyInjection\Exception\RuntimeException;

class InvalidPathEnvironmentVariableException extends RuntimeException implements ConfigurationErrorInterface
{
    public static function notAString(string $variableName, mixed $value): self
    {
        return new self(sprintf('Environment variable "%s" must be a path, got "%s".', $variableName, get_debug_type($value)));
    }

    public static function emptyValue(string $variableName): self
    {
        return new self(sprintf('Environment variable "%s" must be a path, got an empty value.', $variableName));
    }
}
