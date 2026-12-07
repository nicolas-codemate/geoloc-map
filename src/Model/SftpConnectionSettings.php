<?php

declare(strict_types=1);

namespace App\Model;

use SensitiveParameter;

final readonly class SftpConnectionSettings
{
    public function __construct(
        public string $host,
        public int $port,
        public string $username,
        #[SensitiveParameter]
        public ?string $password,
        public ?string $privateKeyPath,
        #[SensitiveParameter]
        public ?string $privateKeyPassphrase,
        public ?string $hostFingerprint,
        public string $rootPath,
    ) {
    }
}
