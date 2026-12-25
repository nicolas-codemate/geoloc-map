<?php

declare(strict_types=1);

namespace App\Form\Model;

final class QueryParameterSettings
{
    public ?string $key = null;

    public ?string $value = null;

    public ?string $storedKey = null;

    public static function fromStoredParameter(string $storedKey, mixed $storedValue, bool $storedValueIsSecret): self
    {
        $queryParameterSettings = new self();
        $queryParameterSettings->key = $storedKey;
        $queryParameterSettings->storedKey = $storedKey;
        $queryParameterSettings->value = $storedValueIsSecret ? null : self::formatStoredValue($storedValue);

        return $queryParameterSettings;
    }

    public static function formatStoredValue(mixed $storedValue): string
    {
        if (is_string($storedValue)) {
            return $storedValue;
        }

        return json_encode($storedValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
