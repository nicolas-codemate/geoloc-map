<?php

declare(strict_types=1);

namespace App\Model;

final readonly class StoredMapPivot
{
    private const string UNREADABLE_OBJECT_LABEL_SEPARATOR = "\u{202F}; ";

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

    /**
     * @param list<string> $unreadableObjectLabels
     */
    public static function joinUnreadableObjectLabels(array $unreadableObjectLabels): string
    {
        return implode(self::UNREADABLE_OBJECT_LABEL_SEPARATOR, $unreadableObjectLabels);
    }
}
