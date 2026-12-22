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
    private readonly PivotNameRegistry $nameRegistryIgnoringCase;

    /**
     * @var array<string, string>
     */
    private array $firstOwnerDescriptionsByName = [];

    public function __construct()
    {
        $this->nameRegistryIgnoringCase = new PivotNameRegistry();
    }

    /**
     * @return bool true when the name is registered, false when an earlier map already holds it
     */
    public function registerOrReportDuplicate(string $mapName, string $mapNamePath, string $ownerDescription, PivotMessages $messages, PivotReadingMode $readingMode): bool
    {
        return match ($readingMode) {
            PivotReadingMode::Strict => $this->nameRegistryIgnoringCase->registerOrReportDuplicate($mapName, $mapNamePath, $ownerDescription, $messages),
            PivotReadingMode::Tolerant => $this->registerOrWarnThatTheMapIsIgnored($mapName, $mapNamePath, $ownerDescription, $messages),
        };
    }

    private function registerOrWarnThatTheMapIsIgnored(string $mapName, string $mapNamePath, string $ownerDescription, PivotMessages $messages): bool
    {
        $firstOwnerDescription = $this->firstOwnerDescriptionsByName[$mapName] ?? null;
        $this->firstOwnerDescriptionsByName[$mapName] ??= $ownerDescription;

        $earlierHolderIgnoringCase = $this->nameRegistryIgnoringCase->registerOrFindEarlierHolder($mapName, $ownerDescription);
        if (null === $earlierHolderIgnoringCase) {
            return true;
        }

        $messages->addWarning($mapNamePath, self::describeWhyTheMapIsIgnored($mapName, $firstOwnerDescription, $earlierHolderIgnoringCase));

        return false;
    }

    /**
     * @param array{name: string, ownerDescription: string} $earlierHolderIgnoringCase
     */
    private static function describeWhyTheMapIsIgnored(string $mapName, ?string $firstOwnerDescription, array $earlierHolderIgnoringCase): string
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
            $earlierHolderIgnoringCase['name'],
            $earlierHolderIgnoringCase['ownerDescription'],
        );
    }
}
