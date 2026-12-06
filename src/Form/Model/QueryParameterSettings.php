<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Security\SecretQueryParameterKey;
use App\Validator\QueryParameterKeyRequirements;

final class QueryParameterSettings
{
    #[QueryParameterKeyRequirements]
    public ?string $key = null;

    public ?string $value = null;

    public ?string $storedKey = null;

    public static function fromStoredParameter(int|string $storedKey, mixed $storedValue): self
    {
        $storedKeyAsString = (string) $storedKey;

        $queryParameterSettings = new self();
        $queryParameterSettings->key = $storedKeyAsString;
        $queryParameterSettings->storedKey = $storedKeyAsString;
        $queryParameterSettings->value = SecretQueryParameterKey::matches($storedKeyAsString)
            ? null
            : self::formatStoredValue($storedValue);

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
