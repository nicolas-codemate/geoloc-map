<?php

declare(strict_types=1);

namespace App\Service;

final readonly class PendingConfigurationImport
{
    /**
     * @param string $configurationFingerprint of the stored configuration when the file was uploaded
     */
    public function __construct(
        public string $id,
        public string $configurationFingerprint,
        public string $fileContents,
    ) {
    }
}
