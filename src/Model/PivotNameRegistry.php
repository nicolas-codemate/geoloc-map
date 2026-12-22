<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The names already read in one list of GEOLOC_OBJECTS, with what owns each of them. A snapshot is a clone.
 */
final class PivotNameRegistry
{
    /**
     * @var array<string, array{name: string, ownerDescription: string}>
     */
    private array $firstHoldersByLowercasedName = [];

    /**
     * @return bool true when the name is registered, false when it is already used
     */
    public function registerOrReportDuplicate(string $name, string $namePath, string $ownerDescription, PivotMessages $messages): bool
    {
        $earlierHolder = $this->registerOrFindEarlierHolder($name, $ownerDescription);
        if (null === $earlierHolder) {
            return true;
        }

        $messages->addError($namePath, sprintf('le nom « %s » est déjà utilisé par %s.', $name, $earlierHolder['ownerDescription']));

        return false;
    }

    /**
     * Names are compared ignoring case, like the forms do, so « Car » and « car » are duplicates.
     *
     * @return array{name: string, ownerDescription: string}|null null when the name is registered
     */
    public function registerOrFindEarlierHolder(string $name, string $ownerDescription): ?array
    {
        $lowercasedName = mb_strtolower($name);
        $earlierHolder = $this->firstHoldersByLowercasedName[$lowercasedName] ?? null;
        $this->firstHoldersByLowercasedName[$lowercasedName] ??= ['name' => $name, 'ownerDescription' => $ownerDescription];

        return $earlierHolder;
    }
}
