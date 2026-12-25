<?php

declare(strict_types=1);

namespace App\Model;

use SensitiveParameter;

final readonly class S3ConnectionSettings
{
    public function __construct(
        public string $bucket,
        public string $prefix,
        public string $region,
        public ?string $endpoint,
        public bool $usesPathStyleEndpoint,
        #[SensitiveParameter]
        public string $accessKeyId,
        #[SensitiveParameter]
        public string $secretAccessKey,
    ) {
    }
}
