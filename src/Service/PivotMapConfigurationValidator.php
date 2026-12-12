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
use App\Validator\HttpSourceRequirements;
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
 *
 * The tolerant reading applies the same rules to one map: an invalid value gets its default, an invalid day, slot,
 * rule or object is dropped, and each of them is a warning.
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
        'default_latitude' => [MapConfig::DEFAULT_COORDINATE, ''],
        'default_longitude' => [MapConfig::DEFAULT_COORDINATE, ''],
        'default_zoom_level' => [MapConfig::DEFAULT_ZOOM_LEVEL, ''],
        'refresh_interval' => [MapConfig::DEFAULT_REFRESH_INTERVAL, ' ms'],
        'last_known_position_max_age' => [MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE, ' s'],
    ];

    private const array HTTP_SOURCE_STRING_KEYS = [
        'url' => GeolocatedObjectUrlRequirements::NOT_A_STRING_MESSAGE,
        'latitude_json_path' => CoordinateJsonPathRequirements::NOT_A_STRING_MESSAGE,
        'longitude_json_path' => CoordinateJsonPathRequirements::NOT_A_STRING_MESSAGE,
    ];

    private const string TIME_RANGES_NOT_A_LIST_MESSAGE = 'les règles horaires doivent être une liste.';

    private const string TIME_RANGE_NOT_AN_OBJECT_MESSAGE = 'la règle horaire doit être un objet JSON.';

    private const string TIME_SLOTS_NOT_A_LIST_MESSAGE = 'les créneaux doivent être une liste.';

    private const string OBJECTS_NOT_A_LIST_MESSAGE = 'les objets doivent être une liste.';

    private const string DEFAULT_VALUE_APPLIED_MESSAGE = 'La valeur par défaut %s%s est appliquée.';

    private const string DEFAULT_CUSTOM_MESSAGE_APPLIED_MESSAGE = 'Le message par défaut est appliqué.';

    private const string VALUE_KEPT_IN_JSON_MODE_MESSAGE = "La valeur est conservée en mode json, mais l'import la refuse.";

    private const string DAY_IGNORED_MESSAGE = 'Le jour est ignoré.';

    private const string TIME_SLOT_IGNORED_MESSAGE = 'Le créneau est ignoré.';

    private const string TIME_RANGE_IGNORED_MESSAGE = 'La règle est ignorée.';

    private const string TIME_RANGE_APPLIED_AS_CLOSED_MESSAGE = 'La règle est appliquée comme une règle « closed ».';

    private const string ONE_MINUTE_TIME_RANGE_APPLIED_AS_CLOSED_MESSAGE = "Une règle qui n'ouvre qu'une minute est appliquée comme une règle « closed ».";

    private const string TIME_SLOT_APPLIED_MESSAGE = 'Le créneau appliqué est de %s à %s.';

    private const string OBJECT_IGNORED_MESSAGE = "L'objet est ignoré.";

    private const string TIME_RANGES_IGNORED_MESSAGE = 'Les règles horaires sont ignorées.';

    private const string OBJECTS_IGNORED_MESSAGE = 'Les objets sont ignorés.';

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
        $descriptionsByLowercasedMapName = [];

        foreach ($decodedMapConfigurations as $mapIndex => $mapConfiguration) {
            $mapRank = $mapIndex + 1;
            $mapPositionInFile = sprintf('%s carte du fichier', self::formatOrdinal($mapRank));
            $normalizedMapConfiguration = $this->validateMap(
                $mapConfiguration,
                $this->describeMapInFile($mapConfiguration, $mapRank, $mapPositionInFile),
                $mapPositionInFile,
                $descriptionsByLowercasedMapName,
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

    public static function describeMapByName(string $mapName): string
    {
        return sprintf("Carte «\u{202F}%s\u{202F}»", $mapName);
    }

    private function describeMapInFile(mixed $mapConfiguration, int $mapRank, string $mapPositionInFile): string
    {
        $mapName = self::isJsonObject($mapConfiguration) ? ($mapConfiguration['mapName'] ?? null) : null;
        $mapNameIsUsable = is_string($mapName) && [] === $this->listViolationMessages($mapName, new MapNameRequirements());

        if ($mapNameIsUsable) {
            return sprintf('%s (%s du fichier)', self::describeMapByName($mapName), self::formatOrdinal($mapRank));
        }

        return $mapPositionInFile;
    }

    private static function formatOrdinal(int $rank): string
    {
        return 1 === $rank ? '1re' : $rank . 'e';
    }

    private static function mapKeyPath(string $mapLabel, string $mapKey): string
    {
        return sprintf('%s, %s', $mapLabel, $mapKey);
    }

    /**
     * Reads one map the way the import does, but never refuses it: the map was found by its name, so the name is not checked.
     *
     * @param array<mixed> $mapConfiguration
     */
    public function readMapTolerantly(array $mapConfiguration, string $mapName): PivotTolerantReading
    {
        $mapLabel = self::describeMapByName($mapName);
        $warnings = [];

        $this->warnAboutUnknownKeys($mapConfiguration, self::MAP_KEYS, $mapLabel, $warnings);
        $knownValues = self::keepKnownKeysWithAValue($mapConfiguration, self::MAP_KEYS);

        $normalizedValue = [
            'mapName' => $mapName,
            'default_latitude' => $this->readNumberOrDefault($knownValues, 'default_latitude', new DefaultLatitudeRequirements(), $mapLabel, $warnings),
            'default_longitude' => $this->readNumberOrDefault($knownValues, 'default_longitude', new DefaultLongitudeRequirements(), $mapLabel, $warnings),
            'default_zoom_level' => $this->readNumberOrDefault($knownValues, 'default_zoom_level', new DefaultZoomLevelRequirements(), $mapLabel, $warnings),
            'refresh_interval' => $this->readWholeNumberOrDefault(
                $knownValues,
                'refresh_interval',
                new RefreshIntervalRequirements(),
                RefreshIntervalRequirements::MINIMUM_IN_MILLISECONDS,
                RefreshIntervalRequirements::MAXIMUM_IN_MILLISECONDS,
                $mapLabel,
                $warnings,
            ),
            'last_known_position_max_age' => $this->readWholeNumberOrDefault(
                $knownValues,
                'last_known_position_max_age',
                new LastKnownPositionMaxAgeRequirements(),
                LastKnownPositionMaxAgeRequirements::MINIMUM_IN_SECONDS,
                LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS,
                $mapLabel,
                $warnings,
            ),
        ];

        if (array_key_exists('custom_message', $knownValues)) {
            $customMessageViolations = $this->listViolationMessages($knownValues['custom_message'], new CustomMessageRequirements());
            if ([] === $customMessageViolations) {
                $normalizedValue['custom_message'] = $knownValues['custom_message'];
            } else {
                $warnings[] = self::formatMessage(
                    self::mapKeyPath($mapLabel, 'custom_message'),
                    implode(' ', $customMessageViolations) . ' ' . self::DEFAULT_CUSTOM_MESSAGE_APPLIED_MESSAGE,
                );
            }
        }

        if (array_key_exists('time_ranges', $knownValues)) {
            $normalizedValue['time_ranges'] = $this->readTimeRangesAtPath($knownValues['time_ranges'], self::mapKeyPath($mapLabel, 'time_ranges'), $warnings);
        }

        $normalizedValue['objects'] = $this->readObjectsTolerantly($knownValues['objects'] ?? [], self::mapKeyPath($mapLabel, 'objects'), $warnings);

        return new PivotTolerantReading($normalizedValue, $warnings);
    }

    /**
     * @param mixed $timeRanges the "time_ranges" value of one map in pivot format
     *
     * @return PivotTolerantReading its normalized value is keyed by the index of the rule, a dropped rule leaves a hole
     */
    public function readTimeRangesTolerantly(mixed $timeRanges, string $mapName): PivotTolerantReading
    {
        $warnings = [];
        $normalizedTimeRanges = $this->readTimeRangesAtPath($timeRanges, self::mapKeyPath(self::describeMapByName($mapName), 'time_ranges'), $warnings);

        return new PivotTolerantReading($normalizedTimeRanges, $warnings);
    }

    /**
     * @param array<string, mixed> $knownValues
     * @param list<string>         $warnings
     */
    private function readNumberOrDefault(array $knownValues, string $mapKey, Constraint $constraint, string $mapLabel, array &$warnings): int|float
    {
        [$defaultValue, $defaultValueUnit] = self::MAP_DEFAULT_VALUES[$mapKey];
        if (!array_key_exists($mapKey, $knownValues)) {
            return $defaultValue;
        }

        $violationMessages = $this->listViolationMessages($knownValues[$mapKey], $constraint);
        if ([] === $violationMessages) {
            return $knownValues[$mapKey];
        }

        $warnings[] = self::formatMessage(
            self::mapKeyPath($mapLabel, $mapKey),
            implode(' ', $violationMessages) . ' ' . sprintf(self::DEFAULT_VALUE_APPLIED_MESSAGE, $defaultValue, $defaultValueUnit),
        );

        return $defaultValue;
    }

    /**
     * A whole number inside the range of the constraint but not a multiple of its unit is kept: json mode has always served it.
     *
     * @param array<string, mixed> $knownValues
     * @param list<string>         $warnings
     */
    private function readWholeNumberOrDefault(
        array $knownValues,
        string $mapKey,
        Constraint $constraint,
        int $minimum,
        int $maximum,
        string $mapLabel,
        array &$warnings,
    ): int {
        [$defaultValue, $defaultValueUnit] = self::MAP_DEFAULT_VALUES[$mapKey];
        $defaultWholeNumber = (int) $defaultValue;
        if (!array_key_exists($mapKey, $knownValues)) {
            return $defaultWholeNumber;
        }

        $value = $knownValues[$mapKey];
        $violationMessages = $this->listViolationMessages($value, $constraint);
        if ([] === $violationMessages) {
            return $value;
        }

        $explanation = implode(' ', $violationMessages) . self::describeValueRead($value, $defaultValueUnit);
        if (is_int($value) && $value >= $minimum && $value <= $maximum) {
            $warnings[] = self::formatMessage(self::mapKeyPath($mapLabel, $mapKey), $explanation . ' ' . self::VALUE_KEPT_IN_JSON_MODE_MESSAGE);

            return $value;
        }

        $warnings[] = self::formatMessage(
            self::mapKeyPath($mapLabel, $mapKey),
            $explanation . ' ' . sprintf(self::DEFAULT_VALUE_APPLIED_MESSAGE, $defaultValue, $defaultValueUnit),
        );

        return $defaultWholeNumber;
    }

    /**
     * @param list<string> $warnings
     *
     * @return array<int, array<string, mixed>>
     */
    private function readTimeRangesAtPath(mixed $timeRanges, string $timeRangesPath, array &$warnings): array
    {
        if (null === $timeRanges) {
            return [];
        }

        if (!is_array($timeRanges) || !array_is_list($timeRanges)) {
            $warnings[] = self::formatMessage($timeRangesPath, self::TIME_RANGES_NOT_A_LIST_MESSAGE . ' ' . self::TIME_RANGES_IGNORED_MESSAGE);

            return [];
        }

        $normalizedTimeRanges = [];
        foreach ($timeRanges as $timeRangeIndex => $timeRange) {
            $normalizedTimeRange = $this->readTimeRangeTolerantly($timeRange, sprintf('%s[%d]', $timeRangesPath, $timeRangeIndex), $warnings);
            if (null !== $normalizedTimeRange) {
                $normalizedTimeRanges[$timeRangeIndex] = $normalizedTimeRange;
            }
        }

        return $normalizedTimeRanges;
    }

    /**
     * @param list<string> $warnings
     *
     * @return array<string, mixed>|null null when the rule is dropped
     */
    private function readTimeRangeTolerantly(mixed $timeRange, string $timeRangePath, array &$warnings): ?array
    {
        if (!self::isJsonObject($timeRange)) {
            $warnings[] = self::formatMessage($timeRangePath, self::TIME_RANGE_NOT_AN_OBJECT_MESSAGE . ' ' . self::TIME_RANGE_IGNORED_MESSAGE);

            return null;
        }

        $normalizedTimeRange = $this->warnAboutLegacyAndUnknownTimeRangeKeys($timeRange, $timeRangePath, $warnings);

        $keptDays = $this->keepValidDays($normalizedTimeRange['days'] ?? null, $timeRangePath . '.days', $warnings);
        if (null === $keptDays) {
            return null;
        }
        $normalizedTimeRange['days'] = $keptDays;

        if (array_key_exists('timeSlots', $timeRange)) {
            return $this->readTimeRangeWithTimeSlotsTolerantly($timeRange['timeSlots'], $normalizedTimeRange, $timeRangePath, $warnings);
        }

        return $this->readTimeRangeWithSingleSlotTolerantly($normalizedTimeRange, $timeRangePath, $warnings);
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<string>|null null when no day is left
     */
    private function keepValidDays(mixed $days, string $daysPath, array &$warnings): ?array
    {
        if (!is_array($days) || !array_is_list($days)) {
            $this->warnThatTheRuleHasNoUsableDays($days, $daysPath, $warnings);

            return null;
        }

        $keptDays = [];
        foreach ($days as $dayIndex => $day) {
            $violationMessages = $this->listViolationMessages([$day], new ExistingTimeRuleDays());
            if ([] === $violationMessages) {
                $keptDays[] = $day;

                continue;
            }

            $warnings[] = self::formatMessage(
                sprintf('%s[%d]', $daysPath, $dayIndex),
                implode(' ', $violationMessages) . ' ' . self::DAY_IGNORED_MESSAGE,
            );
        }

        if ([] === $keptDays) {
            $this->warnThatTheRuleHasNoUsableDays([], $daysPath, $warnings);

            return null;
        }

        return $keptDays;
    }

    /**
     * @param list<string> $warnings
     */
    private function warnThatTheRuleHasNoUsableDays(mixed $days, string $daysPath, array &$warnings): void
    {
        $errors = [];
        $this->validateDays($days, $daysPath, $errors);

        self::appendErrorsAsWarnings($errors, self::TIME_RANGE_IGNORED_MESSAGE, $warnings);
    }

    /**
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>|null null when the rule is dropped
     */
    private function readTimeRangeWithTimeSlotsTolerantly(mixed $timeSlots, array $normalizedTimeRange, string $timeRangePath, array &$warnings): ?array
    {
        $normalizedTimeRange = self::dropBoundsNextToTimeSlots($normalizedTimeRange, $timeRangePath, $warnings);
        $timeSlotsPath = $timeRangePath . '.timeSlots';

        if (!is_array($timeSlots) || !array_is_list($timeSlots)) {
            $warnings[] = self::formatMessage($timeSlotsPath, self::TIME_SLOTS_NOT_A_LIST_MESSAGE . ' ' . self::TIME_RANGE_IGNORED_MESSAGE);

            return null;
        }

        $keptTimeSlots = [];
        foreach ($timeSlots as $timeSlotIndex => $timeSlot) {
            $timeSlotPath = sprintf('%s[%d]', $timeSlotsPath, $timeSlotIndex);

            $normalizedTimeSlot = $this->normalizeTimeSlot($timeSlot, $timeSlotPath, $warnings);

            $violationMessages = $this->listViolationMessages([...$keptTimeSlots, $normalizedTimeSlot], new TimeSlotsRequirements());
            if ([] !== $violationMessages) {
                $warnings[] = self::formatMessage($timeSlotPath, implode(' ', $violationMessages) . ' ' . self::TIME_SLOT_IGNORED_MESSAGE);

                continue;
            }

            $keptTimeSlots[] = $normalizedTimeSlot;
        }

        if ([] === $keptTimeSlots) {
            $warnings[] = self::formatMessage($timeSlotsPath, new TimeSlotsRequirements()->noTimeSlotMessage . ' ' . self::TIME_RANGE_IGNORED_MESSAGE);

            return null;
        }

        $normalizedTimeRange['timeSlots'] = $keptTimeSlots;

        return $normalizedTimeRange;
    }

    /**
     * An absent bound is the default one without a warning: json mode has always read it that way.
     *
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>|null null when the rule is dropped
     */
    private function readTimeRangeWithSingleSlotTolerantly(array $normalizedTimeRange, string $timeRangePath, array &$warnings): ?array
    {
        $startTime = $normalizedTimeRange['startTime'] ?? null;
        if (is_string($startTime) && self::isKeyword($startTime)) {
            return self::dropEndTimeOfKeywordRule($normalizedTimeRange, $startTime, $timeRangePath, $warnings);
        }

        $errors = [];
        if (!self::reportBoundsThatAreNotStrings($normalizedTimeRange, $timeRangePath, $errors)) {
            self::appendErrorsAsWarnings($errors, self::TIME_RANGE_IGNORED_MESSAGE, $warnings);

            return null;
        }

        $startTime = $normalizedTimeRange['startTime'] ?? TimeRange::DEFAULT_START_TIME;
        $endTime = $normalizedTimeRange['endTime'] ?? TimeRange::DEFAULT_END_TIME;

        $violationMessages = $this->listViolationMessages([['startTime' => $startTime, 'endTime' => $endTime]], new TimeSlotsRequirements());
        if ([] === $violationMessages) {
            return [...$normalizedTimeRange, 'startTime' => $startTime, 'endTime' => $endTime];
        }

        return $this->replaceBoundsThatBreakTheTimeSlotRule($normalizedTimeRange, $startTime, $endTime, $violationMessages, $timeRangePath, $warnings);
    }

    /**
     * Bounds such as "24:00", "18h00" or an overnight slot were compared as text with each minute of the day: the rule
     * is replaced by the minutes it opens.
     *
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $violationMessages
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    private function replaceBoundsThatBreakTheTimeSlotRule(
        array $normalizedTimeRange,
        string $startTime,
        string $endTime,
        array $violationMessages,
        string $timeRangePath,
        array &$warnings,
    ): array {
        $explanation = implode(' ', $violationMessages);
        $openMinutes = self::listMinutesOpenedByLegacyBounds($startTime, $endTime);

        // A slot must end after it starts, so a single open minute cannot be kept: closing the day is closer to it than opening it.
        if (count($openMinutes) <= 1) {
            $closedRuleMessage = [] === $openMinutes ? self::TIME_RANGE_APPLIED_AS_CLOSED_MESSAGE : self::ONE_MINUTE_TIME_RANGE_APPLIED_AS_CLOSED_MESSAGE;
            $warnings[] = self::formatMessage($timeRangePath, $explanation . ' ' . $closedRuleMessage);
            unset($normalizedTimeRange['endTime']);

            return [...$normalizedTimeRange, 'startTime' => TimeRange::CLOSED_KEYWORD];
        }

        $firstOpenMinute = $openMinutes[0];
        $lastOpenMinute = $openMinutes[count($openMinutes) - 1];
        $warnings[] = self::formatMessage(
            $timeRangePath,
            $explanation . ' ' . sprintf(self::TIME_SLOT_APPLIED_MESSAGE, $firstOpenMinute, $lastOpenMinute),
        );

        return [...$normalizedTimeRange, 'startTime' => $firstOpenMinute, 'endTime' => $lastOpenMinute];
    }

    /**
     * json mode compared the raw bounds with each minute of the day, and the slot applied keeps the same open minutes.
     *
     * @return list<string> the minutes (H:i) from the start bound to the end bound, both included
     */
    private static function listMinutesOpenedByLegacyBounds(string $startTime, string $endTime): array
    {
        return array_values(array_filter(
            TimeRange::listMinutesOfDay(),
            static fn(string $minute): bool => $minute >= $startTime && $minute <= $endTime,
        ));
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<array<string, mixed>>
     */
    private function readObjectsTolerantly(mixed $objects, string $objectsPath, array &$warnings): array
    {
        if (!is_array($objects) || !array_is_list($objects)) {
            $warnings[] = self::formatMessage($objectsPath, self::OBJECTS_NOT_A_LIST_MESSAGE . ' ' . self::OBJECTS_IGNORED_MESSAGE);

            return [];
        }

        $keptObjects = [];
        $ownerDescriptionsByLowercasedObjectName = [];
        foreach ($objects as $objectIndex => $object) {
            $objectPath = sprintf('%s[%d]', $objectsPath, $objectIndex);
            $ownerDescriptionsBeforeThisObject = $ownerDescriptionsByLowercasedObjectName;
            $objectErrors = [];
            $normalizedObject = $this->validateObject(
                $object,
                $objectPath,
                $objectIndex,
                $ownerDescriptionsByLowercasedObjectName,
                $objectErrors,
                $warnings,
            );

            // A text that is not an absolute URL, for example one holding a space, has always been requested as it is in json mode.
            $urlFormatError = self::formatMessage($objectPath . '.url', GeolocatedObjectUrlRequirements::NOT_AN_ABSOLUTE_URL_MESSAGE);
            $blockingErrors = array_values(array_filter($objectErrors, static fn(string $objectError): bool => $objectError !== $urlFormatError));
            if (count($blockingErrors) < count($objectErrors)) {
                $warnings[] = $urlFormatError . ' ' . self::VALUE_KEPT_IN_JSON_MODE_MESSAGE;
            }

            if ([] === $blockingErrors) {
                $keptObjects[] = $normalizedObject;

                continue;
            }

            $ownerDescriptionsByLowercasedObjectName = $ownerDescriptionsBeforeThisObject;
            self::appendErrorsAsWarnings($blockingErrors, self::OBJECT_IGNORED_MESSAGE, $warnings);
        }

        return $keptObjects;
    }

    /**
     * @param array<string, string> $descriptionsByLowercasedMapName
     * @param list<string>          $errors
     * @param list<string>          $warnings
     *
     * @return array<string, mixed>|null
     */
    private function validateMap(mixed $mapConfiguration, string $mapLabel, string $mapPositionInFile, array &$descriptionsByLowercasedMapName, array &$errors, array &$warnings): ?array
    {
        if (!self::isJsonObject($mapConfiguration)) {
            $errors[] = self::formatMessage($mapLabel, 'la carte doit être un objet JSON.');

            return null;
        }

        $this->warnAboutUnknownKeys($mapConfiguration, self::MAP_KEYS, $mapLabel, $warnings);
        $normalizedMapConfiguration = self::keepKnownKeysWithAValue($mapConfiguration, self::MAP_KEYS);

        foreach (self::MAP_DEFAULT_VALUES as $mapKey => [$defaultValue, $defaultValueUnit]) {
            if (array_key_exists($mapKey, $normalizedMapConfiguration)) {
                continue;
            }

            $normalizedMapConfiguration[$mapKey] = $defaultValue;
            $warnings[] = self::formatMessage(
                self::mapKeyPath($mapLabel, $mapKey),
                sprintf('valeur absente, la valeur par défaut %s%s est appliquée.', $defaultValue, $defaultValueUnit),
            );
        }

        if (!array_key_exists('objects', $normalizedMapConfiguration)) {
            $normalizedMapConfiguration['objects'] = [];
            $warnings[] = self::formatMessage(self::mapKeyPath($mapLabel, 'objects'), 'valeur absente, la carte est importée sans objet.');
        }

        $mapName = $normalizedMapConfiguration['mapName'] ?? null;
        $mapNameIsValid = $this->reportViolations($mapName, new MapNameRequirements(), self::mapKeyPath($mapLabel, 'mapName'), $errors);
        if ($mapNameIsValid && is_string($mapName)) {
            $this->reportDuplicateName(
                $mapName,
                self::mapKeyPath($mapLabel, 'mapName'),
                $descriptionsByLowercasedMapName,
                'la ' . $mapPositionInFile,
                $errors,
            );
        }

        $this->reportViolations($normalizedMapConfiguration['default_latitude'], new DefaultLatitudeRequirements(), self::mapKeyPath($mapLabel, 'default_latitude'), $errors);
        $this->reportViolations($normalizedMapConfiguration['default_longitude'], new DefaultLongitudeRequirements(), self::mapKeyPath($mapLabel, 'default_longitude'), $errors);
        $this->reportViolations($normalizedMapConfiguration['default_zoom_level'], new DefaultZoomLevelRequirements(), self::mapKeyPath($mapLabel, 'default_zoom_level'), $errors);
        $this->reportViolationsWithValueRead(
            $normalizedMapConfiguration['refresh_interval'],
            new RefreshIntervalRequirements(),
            self::MAP_DEFAULT_VALUES['refresh_interval'][1],
            self::mapKeyPath($mapLabel, 'refresh_interval'),
            $errors,
        );
        $this->reportViolationsWithValueRead(
            $normalizedMapConfiguration['last_known_position_max_age'],
            new LastKnownPositionMaxAgeRequirements(),
            self::MAP_DEFAULT_VALUES['last_known_position_max_age'][1],
            self::mapKeyPath($mapLabel, 'last_known_position_max_age'),
            $errors,
        );

        if (array_key_exists('custom_message', $normalizedMapConfiguration)) {
            $this->reportViolations($normalizedMapConfiguration['custom_message'], new CustomMessageRequirements(), self::mapKeyPath($mapLabel, 'custom_message'), $errors);
        }

        if (array_key_exists('time_ranges', $normalizedMapConfiguration)) {
            $normalizedMapConfiguration['time_ranges'] = $this->validateTimeRanges(
                $normalizedMapConfiguration['time_ranges'],
                self::mapKeyPath($mapLabel, 'time_ranges'),
                $errors,
                $warnings,
            );
        }

        $normalizedMapConfiguration['objects'] = $this->validateObjects($normalizedMapConfiguration['objects'], self::mapKeyPath($mapLabel, 'objects'), $errors, $warnings);

        return $normalizedMapConfiguration;
    }

    /**
     * The constraint speaks in the unit of the form, while the file holds a smaller unit: the message adds the value read.
     *
     * @param list<string> $errors
     */
    private function reportViolationsWithValueRead(mixed $value, Constraint $constraint, string $unit, string $path, array &$errors): void
    {
        $valueReadSuffix = self::describeValueRead($value, $unit);

        foreach ($this->listViolationMessages($value, $constraint) as $violationMessage) {
            $errors[] = self::formatMessage($path, $violationMessage . $valueReadSuffix);
        }
    }

    private static function describeValueRead(mixed $value, string $unit): string
    {
        return is_int($value) ? sprintf(' (valeur lue : %d%s)', $value, $unit) : '';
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
            $errors[] = self::formatMessage($timeRangesPath, self::TIME_RANGES_NOT_A_LIST_MESSAGE);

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
            $errors[] = self::formatMessage($timeRangePath, self::TIME_RANGE_NOT_AN_OBJECT_MESSAGE);

            return [];
        }

        $normalizedTimeRange = $this->warnAboutLegacyAndUnknownTimeRangeKeys($timeRange, $timeRangePath, $warnings);

        $this->validateDays($normalizedTimeRange['days'] ?? [], $timeRangePath . '.days', $errors);

        if (array_key_exists('timeSlots', $timeRange)) {
            return $this->normalizeTimeRangeWithTimeSlots($timeRange['timeSlots'], $normalizedTimeRange, $timeRangePath, $errors, $warnings);
        }

        return $this->normalizeTimeRangeWithSingleSlot($normalizedTimeRange, $timeRangePath, $errors, $warnings);
    }

    /**
     * @param array<mixed> $timeRange
     * @param list<string> $warnings
     *
     * @return array<string, mixed> the known keys of the rule that hold a value
     */
    private function warnAboutLegacyAndUnknownTimeRangeKeys(array $timeRange, string $timeRangePath, array &$warnings): array
    {
        $usesLegacyKeys = array_any(self::LEGACY_TIME_RANGE_KEYS, static fn(string $legacyKey): bool => array_key_exists($legacyKey, $timeRange));
        if ($usesLegacyKeys) {
            $warnings[] = self::formatMessage(
                $timeRangePath,
                'les clés « start » et « end » sont ignorées : utilisez « startTime » et « endTime » (erreur d\'une ancienne version du fichier d\'exemple).',
            );
        }

        $this->warnAboutUnknownKeys($timeRange, [...self::TIME_RANGE_KEYS, ...self::LEGACY_TIME_RANGE_KEYS], $timeRangePath, $warnings);

        return self::keepKnownKeysWithAValue($timeRange, self::TIME_RANGE_KEYS);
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
        $normalizedTimeRange = self::dropBoundsNextToTimeSlots($normalizedTimeRange, $timeRangePath, $warnings);

        $normalizedTimeRange['timeSlots'] = $this->validateTimeSlots($timeSlots, $timeRangePath . '.timeSlots', $errors, $warnings);

        return $normalizedTimeRange;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    private static function dropBoundsNextToTimeSlots(array $normalizedTimeRange, string $timeRangePath, array &$warnings): array
    {
        if (array_key_exists('startTime', $normalizedTimeRange) || array_key_exists('endTime', $normalizedTimeRange)) {
            $warnings[] = self::formatMessage($timeRangePath, 'les clés « startTime » et « endTime » sont ignorées à côté de « timeSlots ».');
        }
        unset($normalizedTimeRange['startTime'], $normalizedTimeRange['endTime']);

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
            $errors[] = self::formatMessage($timeSlotsPath, self::TIME_SLOTS_NOT_A_LIST_MESSAGE);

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

            $normalizedTimeSlot = $this->normalizeTimeSlot($timeSlot, $timeSlotPath, $warnings);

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

        if (is_string($startTime) && self::isKeyword($startTime)) {
            return self::dropEndTimeOfKeywordRule($normalizedTimeRange, $startTime, $timeRangePath, $warnings);
        }

        if (!self::reportBoundsThatAreNotStrings($normalizedTimeRange, $timeRangePath, $errors)) {
            return $normalizedTimeRange;
        }

        $normalizedTimeRange = $this->applyDefaultBounds($normalizedTimeRange, $timeRangePath, $warnings);

        $singleTimeSlot = ['startTime' => $normalizedTimeRange['startTime'], 'endTime' => $normalizedTimeRange['endTime']];
        $this->reportViolations([$singleTimeSlot], new TimeSlotsRequirements(), $timeRangePath, $errors);

        return $normalizedTimeRange;
    }

    private static function isKeyword(string $startTime): bool
    {
        return TimeRange::OPEN_KEYWORD === $startTime || TimeRange::CLOSED_KEYWORD === $startTime;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    private static function dropEndTimeOfKeywordRule(array $normalizedTimeRange, string $keyword, string $timeRangePath, array &$warnings): array
    {
        if (array_key_exists('endTime', $normalizedTimeRange)) {
            $warnings[] = self::formatMessage(
                $timeRangePath . '.endTime',
                sprintf('la clé « endTime » est ignorée pour une règle « %s ».', $keyword),
            );
            unset($normalizedTimeRange['endTime']);
        }

        return $normalizedTimeRange;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRange
     * @param list<string>         $errors
     */
    private static function reportBoundsThatAreNotStrings(array $normalizedTimeRange, string $timeRangePath, array &$errors): bool
    {
        $bothBoundsAreStrings = true;
        foreach (self::TIME_SLOT_KEYS as $boundKey) {
            $bound = $normalizedTimeRange[$boundKey] ?? null;
            if (null !== $bound && !is_string($bound)) {
                $errors[] = self::formatMessage($timeRangePath . '.' . $boundKey, "l'heure doit être une chaîne de caractères au format HH:MM.");
                $bothBoundsAreStrings = false;
            }
        }

        return $bothBoundsAreStrings;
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
            $errors[] = self::formatMessage($objectsPath, self::OBJECTS_NOT_A_LIST_MESSAGE);

            return [];
        }

        $normalizedObjects = [];
        $ownerDescriptionsByLowercasedObjectName = [];
        foreach ($objects as $objectIndex => $object) {
            $normalizedObjects[] = $this->validateObject(
                $object,
                sprintf('%s[%d]', $objectsPath, $objectIndex),
                $objectIndex,
                $ownerDescriptionsByLowercasedObjectName,
                $errors,
                $warnings,
            );
        }

        return $normalizedObjects;
    }

    /**
     * @param array<string, string> $ownerDescriptionsByLowercasedObjectName
     * @param list<string>          $errors
     * @param list<string>          $warnings
     *
     * @return array<string, mixed>
     */
    private function validateObject(mixed $object, string $objectPath, int $objectIndex, array &$ownerDescriptionsByLowercasedObjectName, array &$errors, array &$warnings): array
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
            $this->reportDuplicateName($objectName, $objectPath . '.name', $ownerDescriptionsByLowercasedObjectName, sprintf('objects[%d]', $objectIndex), $errors);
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

        foreach (HttpSourceRequirements::constraintsByPivotKey() as $pivotKey => $constraint) {
            $this->reportViolations($normalizedObject[$pivotKey] ?? null, $constraint, $objectPath . '.' . $pivotKey, $errors);
        }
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
     * @param array<string, string> $ownerDescriptionsByLowercasedName
     * @param list<string>          $errors
     */
    private function reportDuplicateName(string $name, string $namePath, array &$ownerDescriptionsByLowercasedName, string $ownerDescription, array &$errors): void
    {
        $lowercasedName = mb_strtolower($name);
        $earlierOwnerDescription = $ownerDescriptionsByLowercasedName[$lowercasedName] ?? null;

        if (null === $earlierOwnerDescription) {
            $ownerDescriptionsByLowercasedName[$lowercasedName] = $ownerDescription;

            return;
        }

        $errors[] = self::formatMessage($namePath, sprintf('le nom « %s » est déjà utilisé par %s.', $name, $earlierOwnerDescription));
    }

    /**
     * @param list<string> $errors
     */
    private function reportViolations(mixed $value, Constraint $constraint, string $path, array &$errors): bool
    {
        $violationMessages = $this->listViolationMessages($value, $constraint);

        foreach ($violationMessages as $violationMessage) {
            $errors[] = self::formatMessage($path, $violationMessage);
        }

        return [] === $violationMessages;
    }

    /**
     * @return list<string>
     */
    private function listViolationMessages(mixed $value, Constraint $constraint): array
    {
        $violationMessages = [];

        foreach ($this->validator->validate($value, $constraint) as $violation) {
            $violationMessages[] = (string) $violation->getMessage();
        }

        return $violationMessages;
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private static function appendErrorsAsWarnings(array $errors, string $consequenceMessage, array &$warnings): void
    {
        foreach ($errors as $error) {
            $warnings[] = $error . ' ' . $consequenceMessage;
        }
    }

    /**
     * @param list<string> $warnings
     */
    private function normalizeTimeSlot(mixed $timeSlot, string $timeSlotPath, array &$warnings): mixed
    {
        if (!self::isJsonObject($timeSlot)) {
            return $timeSlot;
        }

        $this->warnAboutUnknownKeys($timeSlot, self::TIME_SLOT_KEYS, $timeSlotPath, $warnings);

        return self::keepKnownKeysWithAValue($timeSlot, self::TIME_SLOT_KEYS);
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

            $warnings[] = self::formatMessage($path, sprintf('la clé « %s » est inconnue et sera ignorée.', $key));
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
        return sprintf('%s : %s', $path, $message);
    }
}
