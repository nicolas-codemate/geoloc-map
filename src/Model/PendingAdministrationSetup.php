<?php

declare(strict_types=1);

namespace App\Model;

use SensitiveParameter;

/**
 * The setup form shown in this session: the requirements it was built for and the key it generated, if any.
 * The generated key waits here, and only here, until the setup is saved.
 */
final readonly class PendingAdministrationSetup
{
    public function __construct(
        public AdministrationSetupRequirements $requirements,
        #[SensitiveParameter] public ?string $generatedEncodedEncryptionKey,
    ) {
    }
}
