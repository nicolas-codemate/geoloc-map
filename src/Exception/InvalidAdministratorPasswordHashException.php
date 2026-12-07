<?php

declare(strict_types=1);

namespace App\Exception;

use InvalidArgumentException;

class InvalidAdministratorPasswordHashException extends InvalidArgumentException
{
    public static function malformed(): self
    {
        return new self('ADMIN_PASSWORD_HASH is not a password hash: PHP does not recognize its format. A "$" in the value was probably read as a variable: in .env.prod.local and other .env files, wrap the value in single quotes; in a Compose file, write each "$" as "$$". Generate a hash with "php bin/console security:hash-password" (see docs/administration.md, section "The "$" in the hash"). Leave ADMIN_PASSWORD_HASH empty to disable the administration.');
    }
}
