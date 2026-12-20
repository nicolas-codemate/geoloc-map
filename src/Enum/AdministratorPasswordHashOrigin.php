<?php

declare(strict_types=1);

namespace App\Enum;

enum AdministratorPasswordHashOrigin
{
    case EnvironmentVariable;
    case Database;
}
