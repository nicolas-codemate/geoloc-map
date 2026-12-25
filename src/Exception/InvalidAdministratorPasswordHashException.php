<?php

declare(strict_types=1);

namespace App\Exception;

use App\Entity\AdministratorPassword;
use App\Enum\DocumentationSection;
use InvalidArgumentException;

class InvalidAdministratorPasswordHashException extends InvalidArgumentException implements ConfigurationErrorInterface
{
    public static function malformed(): self
    {
        return new self(sprintf(
            'ADMIN_PASSWORD_HASH is not a password hash: PHP does not recognize its format. A "$" in the value was probably read as a variable: in a .env file, wrap the value in single quotes; in a Compose file, write each "$" as "$$". Generate a hash with "php bin/console security:hash-password" (see %s). Leave ADMIN_PASSWORD_HASH empty to disable the administration.',
            DocumentationSection::PasswordHashDollarSign->pointer(),
        ));
    }

    public static function malformedInDatabase(): self
    {
        return new self(sprintf(
            'The administrator password hash stored in the "%s" table of the database is not a password hash: PHP does not recognize its format. Set ADMIN_PASSWORD_HASH to a hash generated with "php bin/console security:hash-password": a non-empty ADMIN_PASSWORD_HASH is used instead of the stored hash (see %s).',
            AdministratorPassword::TABLE_NAME,
            DocumentationSection::DatabaseModeStartup->pointer(),
        ));
    }
}
