<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\PivotReadingMode;

/**
 * The map names already read in one GEOLOC_OBJECTS. The base holds one map per name ignoring case, while json mode
 * serves the first map of a name, and two names that differ only by case at two addresses.
 */
final class PivotMapNameRegistry
{
    /**
     * @var array<string, string>
     */
    private array $firstOwnerDescriptionsByName = [];

    /**
     * @var array<string, array{mapName: string, ownerDescription: string}>
     */
    private array $firstMapsByLowercasedName = [];

    /**
     * @return bool true when the name is registered, false when an earlier map already holds it
     */
    public function registerOrReportDuplicate(string $mapName, string $ownerDescription, string $mapNamePath, PivotMessages $messages, PivotReadingMode $readingMode): bool
    {
        $lowercasedMapName = mb_strtolower($mapName);
        $firstOwnerDescription = $this->firstOwnerDescriptionsByName[$mapName] ?? null;
        $firstMapIgnoringCase = $this->firstMapsByLowercasedName[$lowercasedMapName] ?? null;

        $this->firstOwnerDescriptionsByName[$mapName] ??= $ownerDescription;
        if (null === $firstMapIgnoringCase) {
            $this->firstMapsByLowercasedName[$lowercasedMapName] = ['mapName' => $mapName, 'ownerDescription' => $ownerDescription];

            return true;
        }

        match ($readingMode) {
            PivotReadingMode::Strict => $messages->addError(
                $mapNamePath,
                sprintf('le nom « %s » est déjà utilisé par %s.', $mapName, $firstMapIgnoringCase['ownerDescription']),
            ),
            PivotReadingMode::Tolerant => $messages->addWarning(
                $mapNamePath,
                self::describeWhyTheMapIsIgnored($mapName, $firstOwnerDescription, $firstMapIgnoringCase),
            ),
        };

        return false;
    }

    /**
     * @param array{mapName: string, ownerDescription: string} $firstMapIgnoringCase
     */
    private static function describeWhyTheMapIsIgnored(string $mapName, ?string $firstOwnerDescription, array $firstMapIgnoringCase): string
    {
        if (null !== $firstOwnerDescription) {
            return sprintf(
                'le nom « %s » est déjà utilisé par %s. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l\'importer.',
                $mapName,
                $firstOwnerDescription,
            );
        }

        return sprintf(
            'le nom « %s » ne diffère que par les majuscules de « %s », le nom de %s. Le mode json sert les deux cartes, mais l\'administration ne distingue pas les majuscules dans les noms : la carte est ignorée. Créez-la de nouveau dans l\'administration sous un autre nom.',
            $mapName,
            $firstMapIgnoringCase['mapName'],
            $firstMapIgnoringCase['ownerDescription'],
        );
    }
}
