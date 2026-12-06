<?php

declare(strict_types=1);

namespace App\Security;

final class SecretQueryParameterKey
{
    private const string SECRET_KEY_PATTERN = '/key|token|secret|password|auth/i';

    public static function matches(string $key): bool
    {
        return 1 === preg_match(self::SECRET_KEY_PATTERN, $key);
    }

    /**
     * An imported value can nest a secret, e.g. {"filters": {"api_key": "..."}}.
     */
    private static function matchesAnyKeyInside(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $nestedKey => $nestedValue) {
            if (self::matches((string) $nestedKey) || self::matchesAnyKeyInside($nestedValue)) {
                return true;
            }
        }

        return false;
    }

    public static function isSecretParameter(string $key, mixed $value): bool
    {
        return self::matches($key) || self::matchesAnyKeyInside($value);
    }
}
