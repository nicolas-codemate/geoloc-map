<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\MapConfig;
use App\Model\TimeRange;
use App\Validator\CoordinateJsonPathRequirements;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultLatitudeRequirements;
use App\Validator\DefaultLongitudeRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\ExistingTimeRuleDays;
use App\Validator\GeolocatedObjectNameRequirements;
use App\Validator\GeolocatedObjectUrlRequirements;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\QueryParameterKeyRequirements;
use App\Validator\RefreshIntervalRequirements;
use App\Validator\TimeRuleDaysRequirements;
use App\Validator\TimeSlotsRequirements;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Applies the rules of the administration forms to a decoded GEOLOC_OBJECTS value: any error refuses every map,
 * warnings report the defaults applied and the keys ignored. Messages never print a URL nor a query parameter value.
 */
final readonly class PivotMapConfigurationValidator
{
    private const string ROOT_PATH = 'fichier';

    private const array MAP_KEYS = [
        'mapName',
        'default_latitude',
        'default_longitude',
        'default_zoom_level',
        'refresh_interval',
        'last_known_position_max_age',
        'custom_message',
        'time_ranges',
        'objects',
    ];

    private const array TIME_RANGE_KEYS = ['days', 'startTime', 'endTime', 'timeSlots'];

    private const array LEGACY_TIME_RANGE_KEYS = ['start', 'end'];

    private const array TIME_SLOT_KEYS = ['startTime', 'endTime'];

    private const array OBJECT_KEYS = ['name', 'url', 'query_params', 'latitude_json_path', 'longitude_json_path', 'enable_sandbox'];

    private const array MAP_DEFAULT_VALUES = [
        'default_latitude' => MapConfig::DEFAULT_COORDINATE,
        'default_longitude' => MapConfig::DEFAULT_COORDINATE,
        'default_zoom_level' => MapConfig::DEFAULT_ZOOM_LEVEL,
        'refresh_interval' => MapConfig::DEFAULT_REFRESH_INTERVAL,
        'last_known_position_max_age' => MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE,
    ];

    private const array MAP_DEFAULT_VALUE_UNITS = [
        'default_latitude' => '',
        'default_longitude' => '',
        'default_zoom_level' => '',
        'refresh_interval' => ' ms',
        'last_known_position_max_age' => ' s',
    ];

    private const array HTTP_SOURCE_STRING_KEYS = [
        'url' => GeolocatedObjectUrlRequirements::NOT_A_STRING_MESSAGE,
        'latitude_json_path' => CoordinateJsonPathRequirements::NOT_A_STRING_MESSAGE,
        'longitude_json_path' => CoordinateJsonPathRequirements::NOT_A_STRING_MESSAGE,
    ];

    public function __construct(
        private ValidatorInterface $validator,
    ) {
    }

    public function validate(mixed $decodedMapConfigurations): PivotValidationResult
    {
        if (!is_array($decodedMapConfigurations) || !array_is_list($decodedMapConfigurations)) {
            return new PivotValidationResult([], [self::formatFileMessage('La racine du fichier doit être un tableau de cartes.')], []);
        }

        if ([] === $decodedMapConfigurations) {
            return new PivotValidationResult([], [self::formatFileMessage('Le fichier ne contient aucune carte.')], []);
        }

        $normalizedMapConfigurations = [];
        $errors = [];
        $warnings = [];
        $pathsByLowercasedMapName = [];

        foreach ($decodedMapConfigurations as $mapIndex => $mapConfiguration) {
            $normalizedMapConfiguration = $this->validateMap(
                $mapConfiguration,
                sprintf('cartes[%d]', $mapIndex),
                $pathsByLowercasedMapName,
                $errors,
                $warnings,
            );
            if (null !== $normalizedMapConfiguration) {
                $normalizedMapConfigurations[] = $normalizedMapConfiguration;
            }
        }

        if ([] !== $errors) {
            return new PivotValidationResult([], $errors, $warnings);
        }

        return new PivotValidationResult($normalizedMapConfigurations, $errors, $warnings);
    }

    /**
     * @param array<string, string> $pathsByLowercasedMapName
     * @param list<string>          $errors
     * @param list<string>          $warnings
     *
     * @return array<string, mixed>|null
     */
    private function validateMap(mixed $mapConfiguration, string $mapPath, array &$pathsByLowercasedMapName, array &$errors, array &$warnings): ?array
    {
        if (!self::isJsonObject($mapConfiguration)) {
            $errors[] = self::formatMessage($mapPath, 'la carte doit être un objet JSON.');

            return null;
        }

        $this->warnAboutUnknownKeys($mapConfiguration, self::MAP_KEYS, $mapPath, $warnings);
        $normalizedMapConfiguration = self::keepKnownKeysWithAValue($mapConfiguration, self::MAP_KEYS);

        foreach (self::MAP_DEFAULT_VALUES as $mapKey => $defaultValue) {
            if (array_key_exists($mapKey, $normalizedMapConfiguration)) {
                continue;
            }

            $normalizedMapConfiguration[$mapKey] = $defaultValue;
            $defaultValueUnit = self::MAP_DEFAULT_VALUE_UNITS[$mapKey];
            $warnings[] = self::formatMessage(
                $mapPath . '.' . $mapKey,
                sprintf('valeur absente, la valeur par défaut %s%s est appliquée.', $defaultValue, $defaultValueUnit),
            );
        }

        if (!array_key_exists('objects', $normalizedMapConfiguration)) {
            $normalizedMapConfiguration['objects'] = [];
            $warnings[] = self::formatMessage($mapPath . '.objects', 'valeur absente, la carte est importée sans objet.');
        }

        $mapName = $normalizedMapConfiguration['mapName'] ?? null;
        $mapNameIsValid = $this->reportViolations($mapName, new MapNameRequirements(), $mapPath . '.mapName', $errors);
        if ($mapNameIsValid && is_string($mapName)) {
            $this->reportDuplicateName($mapName, $mapPath . '.mapName', $pathsByLowercasedMapName, $mapPath, $errors);
        }

        $this->reportViolations($normalizedMapConfiguration['default_latitude'], new DefaultLatitudeRequirements(), $mapPath . '.default_latitude', $errors);
        $this->reportViolations($normalizedMapConfiguration['default_longitude'], new DefaultLongitudeRequirements(), $mapPath . '.default_longitude', $errors);
        $this->reportViolations($normalizedMapConfiguration['default_zoom_level'], new DefaultZoomLevelRequirements(), $mapPath . '.default_zoom_level', $errors);
        $this->reportRefreshIntervalViolations($normalizedMapConfiguration['refresh_interval'], $mapPath . '.refresh_interval', $errors);
        $this->reportLastKnownPositionMaxAgeViolations($normalizedMapConfiguration['last_known_position_max_age'], $mapPath . '.last_known_position_max_age', $errors);

        if (array_key_exists('custom_message', $normalizedMapConfiguration)) {
            $this->reportViolations($normalizedMapConfiguration['custom_message'], new CustomMessageRequirements(), $mapPath . '.custom_message', $errors);
        }

        if (array_key_exists('time_ranges', $normalizedMapConfiguration)) {
            $normalizedMapConfiguration['time_ranges'] = $this->validateTimeRanges(
                $normalizedMapConfiguration['time_ranges'],
                $mapPath . '.time_ranges',
                $errors,
                $warnings,
            );
        }

        $normalizedMapConfiguration['objects'] = $this->validateObjects($normalizedMapConfiguration['objects'], $mapPath . '.objects', $errors, $warnings);

        return $normalizedMapConfiguration;
    }

    /**
     * The constraint speaks of seconds as the form does, while the file holds milliseconds.
     *
     * @param list<string> $errors
     */
    private function reportRefreshIntervalViolations(mixed $refreshInterval, string $refreshIntervalPath, array &$errors): void
    {
        $valueReadSuffix = is_int($refreshInterval) ? sprintf(' (valeur lue : %d ms)', $refreshInterval) : '';

        foreach ($this->validator->validate($refreshInterval, new RefreshIntervalRequirements()) as $violation) {
            $errors[] = self::formatMessage($refreshIntervalPath, (string) $violation->getMessage() . $valueReadSuffix);
        }
    }

    /**
     * The constraint speaks of minutes as the form does, while the file holds seconds.
     *
     * @param list<string> $errors
     */
    private function reportLastKnownPositionMaxAgeViolations(mixed $lastKnownPositionMaxAge, string $lastKnownPositionMaxAgePath, array &$errors): void
    {
        $valueReadSuffix = is_int($lastKnownPositionMaxAge) ? sprintf(' (valeur lue : %d s)', $lastKnownPositionMaxAge) : '';

        foreach ($this->validator->validate($lastKnownPositionMaxAge, new LastKnownPositionMaxAgeRequirements()) as $violation) {
            $errors[] = self::formatMessage($lastKnownPositionMaxAgePath, (string) $violation->getMessage() . $valueReadSuffix);
        }
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     *
     * @return list<array<string, mixed>>
     */
    private function validateTimeRanges(mixed $timeRanges, string $timeRangesPath, array &$errors, array &$warnings): array
    {
        if (!is_array($timeRanges) || !array_is_list($timeRanges)) {
            $errors[] = self::formatMessage($timeRangesPath, 'les règles horaires doivent être une liste.');

            return [];
        }

        $normalizedTimeRanges = [];
        foreach ($timeRanges as $timeRangeIndex => $timeRange) {
            $normalizedTimeRanges[] = $this->validateTimeRange($timeRange, sprintf('%s[%d]', $timeRangesPath, $timeRangeIndex), $errors, $warnings);
        }

        return $normalizedTimeRanges;
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     *
     * @return array<string, mixed>
     */
    private function validateTimeRange(mixed $timeRange, string $timeRangePath, array &$errors, array &$warnings): array
    {
        if (!self::isJsonObject($timeRange)) {
            $errors[] = self::formatMessage($timeRangePath, 'la règle horaire doit être un objet JSON.');

            return [];
        }

        $usesLegacyKeys = array_any(self::LEGACY_TIME_RANGE_KEYS, static fn(string $legacyKey): bool => array_key_exists($legacyKey, $timeRange));
        if ($usesLegacyKeys) {
            $warnings[] = self::formatMessage(
                $timeRangePath,
                'les clés « start » et « end » sont ignorées : utilisez « startTime » et « endTime » (erreur d\'une ancienne version du fichier d\'exemple).',
            );
        }

        $this->warnAboutUnknownKeys($timeRange, [...self::TIME_RANGE_KEYS, ...self::LEGACY_TIME_RANGE_KEYS], $timeRangePath, $warnings);
        $normalizedTimeRange = self::keepKnownKeysWithAValue($timeRange, self::TIME_RANGE_KEYS);

        $this->validateDays($normalizedTimeRange['days'] ?? [], $timeRangePath . '.days', $errors);

        if (array_key_exists('timeSlots', $timeRange)) {
            return $this->normalizeTimeRangeWithTimeSlots($timeRange['timeSlots'], $normalizedTimeRange, $timeRangePath, $errors, $warnings);
        }

        return $this->normalizeTimeRangeWithSingleSlot($normalizedTimeRange, $timeRangePath, $errors, $warnings);
    }

    /**
     * @param list<string> $errors
     */
    private function validateDays(mixed $days, string $daysPath, array &$errors): void
    {
        if (!is_array($days) || !array_is_list($days)) {
            $errors[] = self::formatMessage($daysPath, TimeRuleDaysRequirements::NOT_A_LIST_MESSAGE);

            return;
        }

        if ([] === $days) {
            $this->reportViolations($days, new TimeRuleDaysRequirements(), $daysPath, $errors);

            return;
        }

        foreach ($days as $dayIndex => $day) {
            $this->reportViolations([$day], new ExistingTimeRuleDays(), sprintf('%s[%d]', $daysPath, $dayIndex), $errors);
        }
    }

    /**
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $errors
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    private function normalizeTimeRangeWithTimeSlots(
        mixed $timeSlots,
        array $normalizedTimeRange,
        string $timeRangePath,
        array &$errors,
        array &$warnings,
    ): array {
        if (array_key_exists('startTime', $normalizedTimeRange) || array_key_exists('endTime', $normalizedTimeRange)) {
            $warnings[] = self::formatMessage($timeRangePath, 'les clés « startTime » et « endTime » sont ignorées à côté de « timeSlots ».');
        }
        unset($normalizedTimeRange['startTime'], $normalizedTimeRange['endTime']);

        $normalizedTimeRange['timeSlots'] = $this->validateTimeSlots($timeSlots, $timeRangePath . '.timeSlots', $errors, $warnings);

        return $normalizedTimeRange;
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     *
     * @return list<mixed>
     */
    private function validateTimeSlots(mixed $timeSlots, string $timeSlotsPath, array &$errors, array &$warnings): array
    {
        if (!is_array($timeSlots) || !array_is_list($timeSlots)) {
            $errors[] = self::formatMessage($timeSlotsPath, 'les créneaux doivent être une liste.');

            return [];
        }

        if ([] === $timeSlots) {
            $this->reportViolations($timeSlots, new TimeSlotsRequirements(), $timeSlotsPath, $errors);

            return [];
        }

        $normalizedTimeSlots = [];
        $everyTimeSlotIsValid = true;
        foreach ($timeSlots as $timeSlotIndex => $timeSlot) {
            $timeSlotPath = sprintf('%s[%d]', $timeSlotsPath, $timeSlotIndex);

            $normalizedTimeSlot = $timeSlot;
            if (self::isJsonObject($timeSlot)) {
                $this->warnAboutUnknownKeys($timeSlot, self::TIME_SLOT_KEYS, $timeSlotPath, $warnings);
                $normalizedTimeSlot = self::keepKnownKeysWithAValue($timeSlot, self::TIME_SLOT_KEYS);
            }

            $timeSlotIsValid = $this->reportViolations([$normalizedTimeSlot], new TimeSlotsRequirements(), $timeSlotPath, $errors);
            $everyTimeSlotIsValid = $everyTimeSlotIsValid && $timeSlotIsValid;
            $normalizedTimeSlots[] = $normalizedTimeSlot;
        }

        if ($everyTimeSlotIsValid) {
            $this->reportViolations($normalizedTimeSlots, new TimeSlotsRequirements(), $timeSlotsPath, $errors);
        }

        return $normalizedTimeSlots;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $errors
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    private function normalizeTimeRangeWithSingleSlot(array $normalizedTimeRange, string $timeRangePath, array &$errors, array &$warnings): array
    {
        $startTime = $normalizedTimeRange['startTime'] ?? null;

        if (TimeRange::OPEN_KEYWORD === $startTime || TimeRange::CLOSED_KEYWORD === $startTime) {
            if (array_key_exists('endTime', $normalizedTimeRange)) {
                $warnings[] = self::formatMessage(
                    $timeRangePath . '.endTime',
                    sprintf('la clé « endTime » est ignorée pour une règle « %s ».', $startTime),
                );
                unset($normalizedTimeRange['endTime']);
            }

            return $normalizedTimeRange;
        }

        $bothBoundsAreStrings = true;
        foreach (self::TIME_SLOT_KEYS as $boundKey) {
            $bound = $normalizedTimeRange[$boundKey] ?? null;
            if (null !== $bound && !is_string($bound)) {
                $errors[] = self::formatMessage($timeRangePath . '.' . $boundKey, "l'heure doit être une chaîne de caractères au format HH:MM.");
                $bothBoundsAreStrings = false;
            }
        }

        if (!$bothBoundsAreStrings) {
            return $normalizedTimeRange;
        }

        $normalizedTimeRange = $this->applyDefaultBounds($normalizedTimeRange, $timeRangePath, $warnings);

        $singleTimeSlot = ['startTime' => $normalizedTimeRange['startTime'], 'endTime' => $normalizedTimeRange['endTime']];
        $this->reportViolations([$singleTimeSlot], new TimeSlotsRequirements(), $timeRangePath, $errors);

        return $normalizedTimeRange;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    private function applyDefaultBounds(array $normalizedTimeRange, string $timeRangePath, array &$warnings): array
    {
        $startTimeIsMissing = !array_key_exists('startTime', $normalizedTimeRange);
        $endTimeIsMissing = !array_key_exists('endTime', $normalizedTimeRange);

        if ($startTimeIsMissing && $endTimeIsMissing) {
            $warnings[] = self::formatMessage(
                $timeRangePath,
                sprintf('aucun créneau, le créneau par défaut de %s à %s est appliqué.', TimeRange::DEFAULT_START_TIME, TimeRange::DEFAULT_END_TIME),
            );
        } elseif ($startTimeIsMissing) {
            $warnings[] = self::formatMessage(
                $timeRangePath . '.startTime',
                sprintf('valeur absente, la valeur par défaut %s est appliquée.', TimeRange::DEFAULT_START_TIME),
            );
        } elseif ($endTimeIsMissing) {
            $warnings[] = self::formatMessage(
                $timeRangePath . '.endTime',
                sprintf('valeur absente, la valeur par défaut %s est appliquée.', TimeRange::DEFAULT_END_TIME),
            );
        }

        $normalizedTimeRange['startTime'] ??= TimeRange::DEFAULT_START_TIME;
        $normalizedTimeRange['endTime'] ??= TimeRange::DEFAULT_END_TIME;

        return $normalizedTimeRange;
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     *
     * @return list<array<string, mixed>>
     */
    private function validateObjects(mixed $objects, string $objectsPath, array &$errors, array &$warnings): array
    {
        if (!is_array($objects) || !array_is_list($objects)) {
            $errors[] = self::formatMessage($objectsPath, 'les objets doivent être une liste.');

            return [];
        }

        $normalizedObjects = [];
        $pathsByLowercasedObjectName = [];
        foreach ($objects as $objectIndex => $object) {
            $normalizedObjects[] = $this->validateObject(
                $object,
                sprintf('%s[%d]', $objectsPath, $objectIndex),
                $pathsByLowercasedObjectName,
                $errors,
                $warnings,
            );
        }

        return $normalizedObjects;
    }

    /**
     * @param array<string, string> $pathsByLowercasedObjectName
     * @param list<string>          $errors
     * @param list<string>          $warnings
     *
     * @return array<string, mixed>
     */
    private function validateObject(mixed $object, string $objectPath, array &$pathsByLowercasedObjectName, array &$errors, array &$warnings): array
    {
        if (!self::isJsonObject($object)) {
            $errors[] = self::formatMessage($objectPath, "l'objet géolocalisé doit être un objet JSON.");

            return [];
        }

        $this->warnAboutUnknownKeys($object, self::OBJECT_KEYS, $objectPath, $warnings);
        $normalizedObject = self::keepKnownKeysWithAValue($object, self::OBJECT_KEYS);

        $objectName = $normalizedObject['name'] ?? null;
        $objectNameIsValid = $this->reportViolations($objectName, new GeolocatedObjectNameRequirements(), $objectPath . '.name', $errors);
        if ($objectNameIsValid && is_string($objectName)) {
            $this->reportDuplicateName($objectName, $objectPath . '.name', $pathsByLowercasedObjectName, $objectPath, $errors);
        }

        $this->validateSource($normalizedObject, $objectPath, $errors);

        if (array_key_exists('query_params', $normalizedObject)) {
            $this->validateQueryParameters($normalizedObject['query_params'], $objectPath . '.query_params', $errors);

            if ([] === $normalizedObject['query_params']) {
                unset($normalizedObject['query_params']);
            }
        }

        return $normalizedObject;
    }

    /**
     * @param array<string, mixed> $normalizedObject
     * @param list<string>         $errors
     */
    private function validateSource(array $normalizedObject, string $objectPath, array &$errors): void
    {
        $sandboxEnabled = $normalizedObject['enable_sandbox'] ?? false;
        if (!is_bool($sandboxEnabled)) {
            $errors[] = self::formatMessage($objectPath . '.enable_sandbox', 'le mode simulation doit valoir true ou false.');

            return;
        }

        if ($sandboxEnabled) {
            foreach (self::HTTP_SOURCE_STRING_KEYS as $sourceKey => $notAStringMessage) {
                $sourceValue = $normalizedObject[$sourceKey] ?? null;
                if (null !== $sourceValue && !is_string($sourceValue)) {
                    $errors[] = self::formatMessage($objectPath . '.' . $sourceKey, $notAStringMessage);
                }
            }

            return;
        }

        $this->reportViolations($normalizedObject['url'] ?? null, new GeolocatedObjectUrlRequirements(), $objectPath . '.url', $errors);
        $this->reportViolations($normalizedObject['latitude_json_path'] ?? null, new CoordinateJsonPathRequirements(), $objectPath . '.latitude_json_path', $errors);
        $this->reportViolations($normalizedObject['longitude_json_path'] ?? null, new CoordinateJsonPathRequirements(), $objectPath . '.longitude_json_path', $errors);
    }

    /**
     * @param list<string> $errors
     */
    private function validateQueryParameters(mixed $queryParameters, string $queryParametersPath, array &$errors): void
    {
        if (!is_array($queryParameters)) {
            $errors[] = self::formatMessage($queryParametersPath, 'les paramètres doivent être un objet JSON.');

            return;
        }

        foreach ($queryParameters as $queryParameterKey => $queryParameterValue) {
            $queryParameterKeyAsString = (string) $queryParameterKey;
            $this->reportViolations($queryParameterKeyAsString, new QueryParameterKeyRequirements(), $queryParametersPath, $errors);

            if (self::containsNonFiniteNumber([$queryParameterValue])) {
                $errors[] = self::formatMessage(
                    $queryParametersPath . '.' . $queryParameterKeyAsString,
                    'la valeur contient un nombre trop grand pour être enregistré.',
                );
            }
        }
    }

    /**
     * Names are compared ignoring case, like the forms do, so « Car » and « car » are duplicates.
     *
     * @param array<string, string> $pathsByLowercasedName
     * @param list<string>          $errors
     */
    private function reportDuplicateName(string $name, string $namePath, array &$pathsByLowercasedName, string $ownerPath, array &$errors): void
    {
        $lowercasedName = mb_strtolower($name);
        $earlierOwnerPath = $pathsByLowercasedName[$lowercasedName] ?? null;

        if (null === $earlierOwnerPath) {
            $pathsByLowercasedName[$lowercasedName] = $ownerPath;

            return;
        }

        $errors[] = self::formatMessage($namePath, sprintf('le nom « %s » est déjà utilisé par %s.', $name, $earlierOwnerPath));
    }

    /**
     * @param list<string> $errors
     */
    private function reportViolations(mixed $value, Constraint $constraint, string $path, array &$errors): bool
    {
        $violations = $this->validator->validate($value, $constraint);

        foreach ($violations as $violation) {
            $errors[] = self::formatMessage($path, (string) $violation->getMessage());
        }

        return 0 === count($violations);
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $knownKeys
     * @param list<string> $warnings
     */
    private function warnAboutUnknownKeys(array $values, array $knownKeys, string $path, array &$warnings): void
    {
        foreach (array_keys($values) as $key) {
            if (in_array($key, $knownKeys, true)) {
                continue;
            }

            $warnings[] = self::formatMessage($path, sprintf('la clé « %s » est inconnue et sera ignorée.', $key));
        }
    }

    /**
     * A null value counts as missing, as in json mode.
     *
     * @param array<mixed> $values
     * @param list<string> $knownKeys
     *
     * @return array<string, mixed>
     */
    private static function keepKnownKeysWithAValue(array $values, array $knownKeys): array
    {
        return array_filter(
            $values,
            static fn(mixed $value, int|string $key): bool => null !== $value && in_array($key, $knownKeys, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * json_decode() gives an empty array for both {} and [], so an empty array passes as an empty object.
     */
    private static function isJsonObject(mixed $value): bool
    {
        return is_array($value) && ([] === $value || !array_is_list($value));
    }

    /**
     * @param array<mixed> $values
     */
    private static function containsNonFiniteNumber(array $values): bool
    {
        foreach ($values as $value) {
            if (is_float($value) && !is_finite($value)) {
                return true;
            }
            if (is_array($value) && self::containsNonFiniteNumber($value)) {
                return true;
            }
        }

        return false;
    }

    public static function formatFileMessage(string $message): string
    {
        return self::formatMessage(self::ROOT_PATH, $message);
    }

    private static function formatMessage(string $path, string $message): string
    {
        return sprintf('%s : %s', $path, $message);
    }
}
