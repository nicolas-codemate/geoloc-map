<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\EncryptionKeyOrigin;
use SensitiveParameter;

final readonly class GeolocEncryptionKey
{
    public function __construct(
        #[SensitiveParameter]
        public string $encodedKey,
        public EncryptionKeyOrigin $origin,
    ) {
    }
}
