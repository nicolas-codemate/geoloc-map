<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\AdministratorPasswordHashOrigin;
use SensitiveParameter;

final readonly class AdministratorPasswordHashValue
{
    public function __construct(
        #[SensitiveParameter]
        public string $hash,
        public AdministratorPasswordHashOrigin $origin,
    ) {
    }
}
