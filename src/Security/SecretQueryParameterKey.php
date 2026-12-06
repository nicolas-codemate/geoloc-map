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
}
