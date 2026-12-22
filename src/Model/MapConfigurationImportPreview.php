<?php

declare(strict_types=1);

namespace App\Model;

final readonly class MapConfigurationImportPreview
{
    /**
     * @param list<string>             $addedMapNames
     * @param list<ModifiedMapPreview> $modifiedMaps
     * @param list<string>             $deletedMapNames
     * @param list<string>             $unchangedMapNames
     * @param list<string>             $notes                    e.g. a stored object that cannot be decrypted
     * @param list<string>             $unreadableStoredObjectLabels of every stored map, a deleted one included, e.g. carte « my_car », objet « Van »
     * @param string                   $configurationFingerprint of the stored configuration the file was compared with
     */
    public function __construct(
        public array $addedMapNames,
        public array $modifiedMaps,
        public array $deletedMapNames,
        public array $unchangedMapNames,
        public array $notes,
        public array $unreadableStoredObjectLabels,
        public string $configurationFingerprint,
    ) {
    }

    public function changesNothing(): bool
    {
        return [] === $this->addedMapNames && [] === $this->modifiedMaps && [] === $this->deletedMapNames;
    }

    public function holdsUnreadableStoredObjects(): bool
    {
        return [] !== $this->unreadableStoredObjectLabels;
    }

    public function joinUnreadableStoredObjectLabels(): string
    {
        return StoredMapPivot::joinUnreadableObjectLabels($this->unreadableStoredObjectLabels);
    }

    /**
     * @return list<string>
     */
    public function listModifiedMapNames(): array
    {
        return array_map(
            static fn(ModifiedMapPreview $modifiedMap): string => $modifiedMap->mapName,
            $this->modifiedMaps,
        );
    }
}
