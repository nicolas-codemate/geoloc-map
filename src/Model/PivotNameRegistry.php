<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The names already read in one list of GEOLOC_OBJECTS, with what owns each of them. A snapshot is a clone.
 */
final class PivotNameRegistry
{
    /**
     * @var array<string, string>
     */
    private array $ownerDescriptionsByLowercasedName = [];

    /**
     * Names are compared ignoring case, like the forms do, so « Car » and « car » are duplicates.
     */
    public function reportDuplicate(string $name, string $namePath, string $ownerDescription, PivotMessages $messages): void
    {
        $lowercasedName = mb_strtolower($name);
        $earlierOwnerDescription = $this->ownerDescriptionsByLowercasedName[$lowercasedName] ?? null;

        if (null === $earlierOwnerDescription) {
            $this->ownerDescriptionsByLowercasedName[$lowercasedName] = $ownerDescription;

            return;
        }

        $messages->addError($namePath, sprintf('le nom « %s » est déjà utilisé par %s.', $name, $earlierOwnerDescription));
    }
}
