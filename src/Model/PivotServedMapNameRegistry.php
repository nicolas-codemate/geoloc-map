<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The map names already read in one GEOLOC_OBJECTS whose maps json mode serves. json mode serves the first map of a
 * name, and two names that differ only by case at two addresses, while the base holds one map per name ignoring case.
 */
final class PivotServedMapNameRegistry
{
    /**
     * @var array<string, string>
     */
    private array $firstOwnerDescriptionsByName = [];

    /**
     * @var array<string, array{mapName: string, ownerDescription: string}>
     */
    private array $keptMapsByLowercasedName = [];

    /**
     * @return bool true when the map is kept, false when an earlier map already holds its name
     */
    public function registerOrReportDuplicate(string $mapName, string $ownerDescription, string $mapNamePath, PivotMessages $messages): bool
    {
        $firstOwnerDescription = $this->firstOwnerDescriptionsByName[$mapName] ?? null;
        if (null !== $firstOwnerDescription) {
            $messages->addWarning($mapNamePath, sprintf(
                'le nom « %s » est déjà utilisé par %s. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l\'importer.',
                $mapName,
                $firstOwnerDescription,
            ));

            return false;
        }
        $this->firstOwnerDescriptionsByName[$mapName] = $ownerDescription;

        $lowercasedMapName = mb_strtolower($mapName);
        $keptMap = $this->keptMapsByLowercasedName[$lowercasedMapName] ?? null;
        if (null !== $keptMap) {
            $messages->addWarning($mapNamePath, sprintf(
                'le nom « %s » ne diffère que par les majuscules de « %s », le nom de %s. Le mode json sert les deux cartes, mais l\'administration ne distingue pas les majuscules dans les noms : la carte est ignorée. Créez-la de nouveau dans l\'administration sous un autre nom.',
                $mapName,
                $keptMap['mapName'],
                $keptMap['ownerDescription'],
            ));

            return false;
        }
        $this->keptMapsByLowercasedName[$lowercasedMapName] = ['mapName' => $mapName, 'ownerDescription' => $ownerDescription];

        return true;
    }
}
