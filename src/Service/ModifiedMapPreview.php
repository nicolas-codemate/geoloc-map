<?php

declare(strict_types=1);

namespace App\Service;

final readonly class ModifiedMapPreview
{
    /**
     * @param list<string> $changeDescriptions empty when a stored object cannot be decrypted, since the map cannot be compared
     */
    public function __construct(
        public string $mapName,
        public array $changeDescriptions,
    ) {
    }
}
