<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\InvalidDayMatcherException;
use App\Exception\InvalidTimeRangeException;
use App\Model\DayMatcher;
use App\Model\TimeRange;
use App\Model\TimeSlot;

/**
 * Errors are the values the json mode crashes on or rejects; warnings are the values it silently
 * skips or ignores, which the import keeps treating the same way.
 */
final readonly class PivotMapConfigurationValidator
{
    private const array OPTIONAL_STRING_OBJECT_KEYS = ['name', 'url', 'latitude_json_path', 'longitude_json_path'];

    /**
     * @param list<mixed> $pivotMapConfigurations
     */
    public function validate(array $pivotMapConfigurations): PivotValidationResult
    {
        $acceptedMapConfigurations = [];
        $errors = [];
        $warnings = [];
        $mapNamesAlreadySeen = [];

        foreach ($pivotMapConfigurations as $mapIndex => $pivotMapConfiguration) {
            if (!is_array($pivotMapConfiguration)) {
                $warnings[] = sprintf('Map at index %d is not an object, skipped', $mapIndex);
                continue;
            }

            $mapName = $pivotMapConfiguration['mapName'] ?? null;
            if (!is_string($mapName) || '' === $mapName) {
                $warnings[] = sprintf('Map at index %d has no "mapName" string, skipped', $mapIndex);
                continue;
            }

            if (in_array($mapName, $mapNamesAlreadySeen, true)) {
                $warnings[] = sprintf('Map at index %d: "mapName" "%s" is already used by an earlier map, skipped', $mapIndex, $mapName);
                continue;
            }
            $mapNamesAlreadySeen[] = $mapName;

            $mapErrors = [];
            $this->validateMapFields($pivotMapConfiguration, sprintf('Map "%s"', $mapName), $mapErrors, $warnings);

            if ([] === $mapErrors) {
                $acceptedMapConfigurations[] = $pivotMapConfiguration;
            }
            array_push($errors, ...$mapErrors);
        }

        return new PivotValidationResult($acceptedMapConfigurations, $errors, $warnings);
    }

    /**
     * @param array<mixed> $pivotMapConfiguration
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function validateMapFields(array $pivotMapConfiguration, string $mapLabel, array &$errors, array &$warnings): void
    {
        foreach (['default_latitude', 'default_longitude'] as $coordinateKey) {
            $coordinate = $pivotMapConfiguration[$coordinateKey] ?? null;
            if (null !== $coordinate && !is_int($coordinate) && !is_float($coordinate)) {
                $errors[] = sprintf('%s: "%s" must be a number', $mapLabel, $coordinateKey);
            } elseif (is_float($coordinate) && !is_finite($coordinate)) {
                $errors[] = sprintf('%s: "%s" must be a finite number', $mapLabel, $coordinateKey);
            }
        }

        foreach (['default_zoom_level', 'refresh_interval'] as $integerKey) {
            $integerValue = $pivotMapConfiguration[$integerKey] ?? null;
            if (null !== $integerValue && !is_int($integerValue)) {
                $errors[] = sprintf('%s: "%s" must be an integer', $mapLabel, $integerKey);
            }
        }

        $customMessage = $pivotMapConfiguration['custom_message'] ?? null;
        if (null !== $customMessage && !is_string($customMessage)) {
            $warnings[] = sprintf('%s: "custom_message" is not a string, ignored', $mapLabel);
        }

        $timeRanges = $pivotMapConfiguration['time_ranges'] ?? null;
        if (null !== $timeRanges && !is_array($timeRanges)) {
            $warnings[] = sprintf('%s: "time_ranges" is not a list, ignored', $mapLabel);
        }
        if (is_array($timeRanges)) {
            foreach ($timeRanges as $timeRangeIndex => $timeRange) {
                $this->validateTimeRange($timeRange, sprintf('%s, time range %s', $mapLabel, $timeRangeIndex), $errors, $warnings);
            }
        }

        $objects = $pivotMapConfiguration['objects'] ?? null;
        if (null !== $objects && !is_array($objects)) {
            $errors[] = sprintf('%s: "objects" must be a list', $mapLabel);
        }
        if (is_array($objects)) {
            foreach ($objects as $objectIndex => $object) {
                $this->validateObject($object, sprintf('%s, object %s', $mapLabel, $objectIndex), $errors, $warnings);
            }
        }
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function validateObject(mixed $object, string $objectLabel, array &$errors, array &$warnings): void
    {
        if (!is_array($object)) {
            $warnings[] = sprintf('%s is not an object, kept with default values', $objectLabel);

            return;
        }

        foreach (self::OPTIONAL_STRING_OBJECT_KEYS as $stringKey) {
            $stringValue = $object[$stringKey] ?? null;
            if (null !== $stringValue && !is_string($stringValue)) {
                $errors[] = sprintf('%s: "%s" must be a string', $objectLabel, $stringKey);
            }
        }

        $queryParameters = $object['query_params'] ?? null;
        if (null !== $queryParameters && !is_array($queryParameters)) {
            $errors[] = sprintf('%s: "query_params" must be an object', $objectLabel);
        }
        if (is_array($queryParameters) && $this->containsNonFiniteNumber($queryParameters)) {
            $errors[] = sprintf('%s: "query_params" must hold finite numbers only', $objectLabel);
        }

        $sandboxEnabled = $object['enable_sandbox'] ?? null;
        if (null !== $sandboxEnabled && !is_bool($sandboxEnabled)) {
            $sandboxEnabledAsRead = (bool) $sandboxEnabled;
            $warnings[] = sprintf(
                '%s: "enable_sandbox" is not a boolean, read as %s',
                $objectLabel,
                $sandboxEnabledAsRead ? 'true' : 'false',
            );
        }
    }

    /**
     * @param array<mixed> $values
     */
    private function containsNonFiniteNumber(array $values): bool
    {
        foreach ($values as $value) {
            if (is_float($value) && !is_finite($value)) {
                return true;
            }
            if (is_array($value) && $this->containsNonFiniteNumber($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function validateTimeRange(mixed $timeRange, string $timeRangeLabel, array &$errors, array &$warnings): void
    {
        if (!is_array($timeRange)) {
            $warnings[] = sprintf('%s is not an object, skipped', $timeRangeLabel);

            return;
        }

        $days = $timeRange['days'] ?? [];
        if (!is_array($days) || !array_is_list($days)) {
            $errors[] = sprintf('%s: "days" must be a list of days', $timeRangeLabel);

            return;
        }

        if ([] === $days) {
            $warnings[] = sprintf('%s has no day, skipped', $timeRangeLabel);

            return;
        }

        $dayMatchers = [];
        foreach ($days as $dayIndex => $day) {
            if (!is_string($day)) {
                $errors[] = sprintf('%s: day %d must be a string', $timeRangeLabel, $dayIndex);
                continue;
            }

            try {
                $dayMatchers[] = DayMatcher::fromString($day);
            } catch (InvalidDayMatcherException $exception) {
                $errors[] = sprintf('%s: %s', $timeRangeLabel, $exception->getMessage());
            }
        }

        if (array_key_exists('start', $timeRange) || array_key_exists('end', $timeRange)) {
            $warnings[] = sprintf('%s uses "start"/"end" keys, which are ignored; use "startTime"/"endTime"', $timeRangeLabel);
        }

        if (array_key_exists('timeSlots', $timeRange)) {
            if (array_key_exists('startTime', $timeRange) || array_key_exists('endTime', $timeRange)) {
                $warnings[] = sprintf('%s has both "timeSlots" and "startTime"/"endTime"; "timeSlots" is used', $timeRangeLabel);
            }

            $this->validateTimeSlots($timeRange['timeSlots'], $dayMatchers, $timeRangeLabel, $errors);

            return;
        }

        foreach (['startTime', 'endTime'] as $legacyTimeKey) {
            $legacyTime = $timeRange[$legacyTimeKey] ?? null;
            if (null !== $legacyTime && !is_string($legacyTime)) {
                $errors[] = sprintf('%s: "%s" must be a string', $timeRangeLabel, $legacyTimeKey);
            }
        }
    }

    /**
     * @param list<DayMatcher> $dayMatchers
     * @param list<string>     $errors
     */
    private function validateTimeSlots(mixed $rawTimeSlots, array $dayMatchers, string $timeRangeLabel, array &$errors): void
    {
        if (!is_array($rawTimeSlots) || !array_is_list($rawTimeSlots)) {
            $errors[] = sprintf('%s: "timeSlots" must be a list', $timeRangeLabel);

            return;
        }

        $timeSlots = [];
        $hasMalformedTimeSlot = false;
        foreach ($rawTimeSlots as $timeSlotIndex => $rawTimeSlot) {
            if (!is_array($rawTimeSlot) || !is_string($rawTimeSlot['startTime'] ?? null) || !is_string($rawTimeSlot['endTime'] ?? null)) {
                $errors[] = sprintf('%s: time slot %d needs string "startTime" and "endTime"', $timeRangeLabel, $timeSlotIndex);
                $hasMalformedTimeSlot = true;
                continue;
            }

            $timeSlots[] = new TimeSlot($rawTimeSlot['startTime'], $rawTimeSlot['endTime']);
        }

        if ($hasMalformedTimeSlot) {
            return;
        }

        try {
            new TimeRange(dayMatchers: $dayMatchers, timeSlots: $timeSlots);
        } catch (InvalidTimeRangeException $exception) {
            $errors[] = sprintf('%s: %s', $timeRangeLabel, $exception->getMessage());
        }
    }
}
