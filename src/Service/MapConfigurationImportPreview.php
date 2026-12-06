<?php

declare(strict_types=1);

namespace App\Service;

final readonly class MapConfigurationImportPreview
{
    /**
     * @param list<string> $addedMapNames
     * @param list<string> $modifiedMapNames
     * @param list<string> $deletedMapNames
     * @param list<string> $unchangedMapNames
     * @param list<string> $notes             e.g. a stored object that cannot be decrypted
     */
    public function __construct(
        public array $addedMapNames,
        public array $modifiedMapNames,
        public array $deletedMapNames,
        public array $unchangedMapNames,
        public array $notes,
    ) {
    }
}
