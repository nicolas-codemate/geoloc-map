<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\Coordinates;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\RefreshIntervalRequirements;

/**
 * Never quotes the value of a URL, of a query parameter or of a custom message: they may hold a secret.
 */
final readonly class MapConfigurationChangeDescriber
{
    private const string OTHER_CHANGE_DESCRIPTION = 'autre modification';

    private const array OBJECT_FIELD_CHANGE_DESCRIPTIONS_BEFORE_QUERY_PARAMETERS = [
        'url' => 'URL modifiée',
    ];

    private const array OBJECT_FIELD_CHANGE_DESCRIPTIONS_AFTER_QUERY_PARAMETERS = [
        'latitude_json_path' => 'chemin de la latitude modifié',
        'longitude_json_path' => 'chemin de la longitude modifié',
        'enable_sandbox' => 'type de source modifié',
    ];

    /**
     * Both maps in the shape a stored map is read back with (MapDefinitionConverter::toPivot()).
     *
     * @param array<string, mixed> $storedPivotMapConfiguration
     * @param array<string, mixed> $importedPivotMapConfiguration
     *
     * @return list<string>
     */
    public function describeChanges(array $storedPivotMapConfiguration, array $importedPivotMapConfiguration): array
    {
        $changeDescriptions = [
            ...$this->describeSettingChanges($storedPivotMapConfiguration, $importedPivotMapConfiguration),
            ...$this->describeCustomMessageChange($storedPivotMapConfiguration, $importedPivotMapConfiguration),
            ...$this->describeTimeRuleChanges(
                $this->readArray($storedPivotMapConfiguration, 'time_ranges'),
                $this->readArray($importedPivotMapConfiguration, 'time_ranges'),
            ),
            ...$this->describeObjectChanges(
                $this->readArray($storedPivotMapConfiguration, 'objects'),
                $this->readArray($importedPivotMapConfiguration, 'objects'),
            ),
        ];

        if ([] === $changeDescriptions && $storedPivotMapConfiguration !== $importedPivotMapConfiguration) {
            return [self::OTHER_CHANGE_DESCRIPTION];
        }

        return $changeDescriptions;
    }

    /**
     * @param array<string, mixed> $storedPivotMapConfiguration
     * @param array<string, mixed> $importedPivotMapConfiguration
     *
     * @return list<string>
     */
    private function describeSettingChanges(array $storedPivotMapConfiguration, array $importedPivotMapConfiguration): array
    {
        $settingFormatters = [
            'default_zoom_level' => [
                'label' => 'niveau de zoom par défaut',
                'formatValue' => $this->formatNumber(...),
            ],
            'default_latitude' => [
                'label' => 'latitude du centre par défaut',
                'formatValue' => $this->formatNumber(...),
            ],
            'default_longitude' => [
                'label' => 'longitude du centre par défaut',
                'formatValue' => $this->formatNumber(...),
            ],
            'refresh_interval' => [
                'label' => 'intervalle de rafraîchissement',
                'formatValue' => $this->formatRefreshIntervalInSeconds(...),
            ],
            'last_known_position_max_age' => [
                'label' => 'dernière position connue affichée pendant',
                'formatValue' => $this->formatLastKnownPositionMaxAgeInMinutes(...),
            ],
        ];

        $settingChangeDescriptions = [];
        foreach ($settingFormatters as $settingKey => $settingFormatter) {
            $storedValue = $storedPivotMapConfiguration[$settingKey] ?? null;
            $importedValue = $importedPivotMapConfiguration[$settingKey] ?? null;

            if ($storedValue === $importedValue || !$this->isNumber($storedValue) || !$this->isNumber($importedValue)) {
                continue;
            }

            $settingChangeDescriptions[] = sprintf(
                '%s : %s → %s',
                $settingFormatter['label'],
                $settingFormatter['formatValue']($storedValue),
                $settingFormatter['formatValue']($importedValue),
            );
        }

        return $settingChangeDescriptions;
    }

    /**
     * @param array<string, mixed> $storedPivotMapConfiguration
     * @param array<string, mixed> $importedPivotMapConfiguration
     *
     * @return list<string>
     */
    private function describeCustomMessageChange(array $storedPivotMapConfiguration, array $importedPivotMapConfiguration): array
    {
        $storedCustomMessage = $storedPivotMapConfiguration['custom_message'] ?? null;
        $importedCustomMessage = $importedPivotMapConfiguration['custom_message'] ?? null;

        if ($storedCustomMessage === $importedCustomMessage) {
            return [];
        }

        if (null === $storedCustomMessage) {
            return ['message personnalisé ajouté'];
        }

        if (null === $importedCustomMessage) {
            return ['message personnalisé retiré'];
        }

        return ['message personnalisé modifié'];
    }

    /**
     * Compares the rules as multisets, so a rule moved to another position is not reported as removed and added again.
     *
     * @param array<mixed> $storedTimeRules
     * @param array<mixed> $importedTimeRules
     *
     * @return list<string>
     */
    private function describeTimeRuleChanges(array $storedTimeRules, array $importedTimeRules): array
    {
        $encodedStoredTimeRules = $this->encodeEach($storedTimeRules);
        $encodedImportedTimeRules = $this->encodeEach($importedTimeRules);

        if ($encodedStoredTimeRules === $encodedImportedTimeRules) {
            return [];
        }

        $addedTimeRuleCount = $this->countEntriesMissingFrom($encodedImportedTimeRules, $encodedStoredTimeRules);
        $removedTimeRuleCount = $this->countEntriesMissingFrom($encodedStoredTimeRules, $encodedImportedTimeRules);

        if (0 === $addedTimeRuleCount && 0 === $removedTimeRuleCount) {
            return ['ordre des règles horaires modifié'];
        }

        $timeRuleChangeDescriptions = [];
        if ($addedTimeRuleCount > 0) {
            $timeRuleChangeDescriptions[] = $addedTimeRuleCount > 1
                ? sprintf('%d règles horaires ajoutées', $addedTimeRuleCount)
                : '1 règle horaire ajoutée';
        }
        if ($removedTimeRuleCount > 0) {
            $timeRuleChangeDescriptions[] = $removedTimeRuleCount > 1
                ? sprintf('%d règles horaires retirées', $removedTimeRuleCount)
                : '1 règle horaire retirée';
        }

        return $timeRuleChangeDescriptions;
    }

    /**
     * Matches the objects by name.
     *
     * @param array<mixed> $storedObjects
     * @param array<mixed> $importedObjects
     *
     * @return list<string>
     */
    private function describeObjectChanges(array $storedObjects, array $importedObjects): array
    {
        $storedObjectsByName = $this->indexObjectsByName($storedObjects);
        $importedObjectsByName = $this->indexObjectsByName($importedObjects);

        $objectChangeDescriptions = [];

        foreach (array_keys($importedObjectsByName) as $importedObjectName) {
            if (!array_key_exists($importedObjectName, $storedObjectsByName)) {
                $objectChangeDescriptions[] = sprintf('objet « %s » ajouté', $importedObjectName);
            }
        }

        foreach ($storedObjectsByName as $storedObjectName => $storedObject) {
            if (!array_key_exists($storedObjectName, $importedObjectsByName)) {
                $objectChangeDescriptions[] = sprintf('objet « %s » retiré', $storedObjectName);

                continue;
            }

            $fieldChangeDescriptions = $this->describeObjectFieldChanges($storedObject, $importedObjectsByName[$storedObjectName]);
            if ([] !== $fieldChangeDescriptions) {
                $objectChangeDescriptions[] = sprintf('objet « %s » : %s', $storedObjectName, implode(', ', $fieldChangeDescriptions));
            }
        }

        $keptObjectNamesInStoredOrder = array_keys(array_intersect_key($storedObjectsByName, $importedObjectsByName));
        $keptObjectNamesInImportedOrder = array_keys(array_intersect_key($importedObjectsByName, $storedObjectsByName));
        if ($keptObjectNamesInStoredOrder !== $keptObjectNamesInImportedOrder) {
            $objectChangeDescriptions[] = 'ordre des objets modifié';
        }

        return $objectChangeDescriptions;
    }

    /**
     * @param array<mixed, mixed> $storedObject
     * @param array<mixed, mixed> $importedObject
     *
     * @return list<string>
     */
    private function describeObjectFieldChanges(array $storedObject, array $importedObject): array
    {
        return [
            ...$this->describeChangedObjectFields($storedObject, $importedObject, self::OBJECT_FIELD_CHANGE_DESCRIPTIONS_BEFORE_QUERY_PARAMETERS),
            ...$this->describeQueryParameterChanges(
                $this->readArray($storedObject, 'query_params'),
                $this->readArray($importedObject, 'query_params'),
            ),
            ...$this->describeChangedObjectFields($storedObject, $importedObject, self::OBJECT_FIELD_CHANGE_DESCRIPTIONS_AFTER_QUERY_PARAMETERS),
        ];
    }

    /**
     * @param array<mixed, mixed>   $storedObject
     * @param array<mixed, mixed>   $importedObject
     * @param array<string, string> $changeDescriptionsByFieldKey
     *
     * @return list<string>
     */
    private function describeChangedObjectFields(array $storedObject, array $importedObject, array $changeDescriptionsByFieldKey): array
    {
        $fieldChangeDescriptions = [];
        foreach ($changeDescriptionsByFieldKey as $fieldKey => $fieldChangeDescription) {
            if (($storedObject[$fieldKey] ?? null) !== ($importedObject[$fieldKey] ?? null)) {
                $fieldChangeDescriptions[] = $fieldChangeDescription;
            }
        }

        return $fieldChangeDescriptions;
    }

    /**
     * @param array<mixed> $storedQueryParameters
     * @param array<mixed> $importedQueryParameters
     *
     * @return list<string>
     */
    private function describeQueryParameterChanges(array $storedQueryParameters, array $importedQueryParameters): array
    {
        if ($storedQueryParameters === $importedQueryParameters) {
            return [];
        }

        $queryParameterChangeDescriptions = [];

        foreach ($importedQueryParameters as $parameterName => $importedParameterValue) {
            if (!array_key_exists($parameterName, $storedQueryParameters)) {
                $queryParameterChangeDescriptions[] = sprintf('paramètre « %s » ajouté', $parameterName);
            } elseif ($storedQueryParameters[$parameterName] !== $importedParameterValue) {
                $queryParameterChangeDescriptions[] = sprintf('paramètre « %s » modifié', $parameterName);
            }
        }

        foreach (array_keys($storedQueryParameters) as $parameterName) {
            if (!array_key_exists($parameterName, $importedQueryParameters)) {
                $queryParameterChangeDescriptions[] = sprintf('paramètre « %s » retiré', $parameterName);
            }
        }

        if ([] === $queryParameterChangeDescriptions) {
            return ['ordre des paramètres modifié'];
        }

        return $queryParameterChangeDescriptions;
    }

    /**
     * @param array<mixed> $objects
     *
     * @return array<array-key, array<mixed, mixed>> an array key turns a numeric object name such as "2024" into an integer
     */
    private function indexObjectsByName(array $objects): array
    {
        $objectsByName = [];
        foreach ($objects as $object) {
            if (!is_array($object) || !is_string($object['name'] ?? null)) {
                continue;
            }

            $objectsByName[$object['name']] = $object;
        }

        return $objectsByName;
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private function encodeEach(array $values): array
    {
        return array_values(array_map(
            static fn(mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR),
            $values,
        ));
    }

    /**
     * Counts each duplicate separately: two identical rules against one is one rule missing.
     *
     * @param list<string> $entries
     * @param list<string> $otherEntries
     */
    private function countEntriesMissingFrom(array $entries, array $otherEntries): int
    {
        $otherEntryCounts = array_count_values($otherEntries);

        $missingEntryCount = 0;
        foreach (array_count_values($entries) as $entry => $entryCount) {
            $missingEntryCount += max(0, $entryCount - ($otherEntryCounts[$entry] ?? 0));
        }

        return $missingEntryCount;
    }

    /**
     * @param array<mixed, mixed> $pivotArray
     *
     * @return array<mixed>
     */
    private function readArray(array $pivotArray, string $key): array
    {
        $value = $pivotArray[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @phpstan-assert-if-true int|float $value
     */
    private function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    private function formatRefreshIntervalInSeconds(int|float $refreshIntervalInMilliseconds): string
    {
        $refreshIntervalInSeconds = $refreshIntervalInMilliseconds / RefreshIntervalRequirements::MILLISECONDS_PER_SECOND;

        return $this->formatDuration($refreshIntervalInSeconds, 'seconde', 'secondes');
    }

    private function formatLastKnownPositionMaxAgeInMinutes(int|float $lastKnownPositionMaxAgeInSeconds): string
    {
        $lastKnownPositionMaxAgeInMinutes = $lastKnownPositionMaxAgeInSeconds / LastKnownPositionMaxAgeRequirements::SECONDS_PER_MINUTE;

        return $this->formatDuration($lastKnownPositionMaxAgeInMinutes, 'minute', 'minutes');
    }

    /**
     * French puts the unit in the plural from 2 on: "1,5 seconde", "2 secondes".
     */
    private function formatDuration(int|float $amount, string $singularUnit, string $pluralUnit): string
    {
        return sprintf('%s %s', $this->formatNumber($amount), $amount >= 2 ? $pluralUnit : $singularUnit);
    }

    /**
     * e.g. 48.8575 reads "48,8575" and 45.0 reads "45".
     */
    private function formatNumber(int|float $number): string
    {
        if (is_int($number)) {
            return (string) $number;
        }

        $formattedNumber = number_format($number, Coordinates::DEFAULT_COORDINATE_DECIMALS, ',', '');
        $formattedNumber = rtrim(rtrim($formattedNumber, '0'), ',');

        return '-0' === $formattedNumber ? '0' : $formattedNumber;
    }
}
