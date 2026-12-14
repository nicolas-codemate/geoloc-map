<?php

declare(strict_types=1);

namespace App\Service;

final readonly class StoredMapPivot
{
    /**
     * @param array<string, mixed>              $pivotMapConfiguration
     * @param list<UnreadableGeolocatedObject> $unreadableGeolocatedObjects
     */
    public function __construct(
        public string $mapName,
        public array $pivotMapConfiguration,
        public array $unreadableGeolocatedObjects,
    ) {
    }

    /**
     * e.g. carte « my_car », objet « Van »
     */
    public static function formatUnreadableObjectLabel(string $mapName, string $unreadableObjectName): string
    {
        return sprintf("carte «\u{202F}%s\u{202F}», objet «\u{202F}%s\u{202F}»", $mapName, $unreadableObjectName);
    }
}
