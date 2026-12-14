<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Entity\TimeRuleDefinition;
use App\Enum\TimeRuleMode;
use App\Model\TimeRule;
use DateTimeImmutable;
use LogicException;

/**
 * Converts a map accepted by PivotMapConfigurationValidator: a missing key or a malformed entry throws a LogicException, nothing is defaulted or skipped.
 * The rules are not checked again: MapConfigBuilder drops an object that breaks a rule, the conversion keeps it.
 */
final readonly class MapDefinitionConverter
{
    /**
     * @param array<string, mixed> $pivotMapConfiguration one map accepted by PivotMapConfigurationValidator
     */
    public function toMapDefinition(array $pivotMapConfiguration, DateTimeImmutable $createdAt): MapDefinition
    {
        $mapDefinition = new MapDefinition(
            name: self::readValidatedMapKey($pivotMapConfiguration, 'mapName'),
            defaultLatitude: (float) self::readValidatedMapKey($pivotMapConfiguration, 'default_latitude'),
            defaultLongitude: (float) self::readValidatedMapKey($pivotMapConfiguration, 'default_longitude'),
            defaultZoomLevel: self::readValidatedMapKey($pivotMapConfiguration, 'default_zoom_level'),
            refreshInterval: self::readValidatedMapKey($pivotMapConfiguration, 'refresh_interval'),
            lastKnownPositionMaxAge: self::readValidatedMapKey($pivotMapConfiguration, 'last_known_position_max_age'),
            customMessage: self::readCustomMessage($pivotMapConfiguration),
            createdAt: $createdAt,
        );

        $timeRules = $pivotMapConfiguration['time_ranges'] ?? [];
        if (!is_array($timeRules)) {
            throw new LogicException('A map accepted by PivotMapConfigurationValidator holds its time rules in a list.');
        }
        foreach ($timeRules as $timeRule) {
            $this->appendTimeRule($mapDefinition, $timeRule);
        }

        foreach (self::readValidatedMapKey($pivotMapConfiguration, 'objects') as $object) {
            $this->appendGeolocatedObject($mapDefinition, $object);
        }

        return $mapDefinition;
    }

    /**
     * @param list<GeolocatedObjectDefinition> $geolocatedObjects
     * @return array<string, mixed> map configuration in pivot format (one entry of GEOLOC_OBJECTS)
     */
    public function toPivot(MapDefinition $mapDefinition, array $geolocatedObjects): array
    {
        $pivotMapConfiguration = [
            'mapName' => $mapDefinition->getName(),
            'default_latitude' => $mapDefinition->getDefaultLatitude(),
            'default_longitude' => $mapDefinition->getDefaultLongitude(),
            'default_zoom_level' => $mapDefinition->getDefaultZoomLevel(),
            'refresh_interval' => $mapDefinition->getRefreshInterval(),
            'last_known_position_max_age' => $mapDefinition->getLastKnownPositionMaxAge(),
        ];

        if (null !== $mapDefinition->getCustomMessage()) {
            $pivotMapConfiguration['custom_message'] = $mapDefinition->getCustomMessage();
        }

        $pivotMapConfiguration['time_ranges'] = array_map(
            $this->timeRuleToPivot(...),
            $mapDefinition->getTimeRules()->getValues(),
        );
        $pivotMapConfiguration['objects'] = array_map(
            $this->geolocatedObjectToPivot(...),
            $geolocatedObjects,
        );

        return $pivotMapConfiguration;
    }

    /**
     * @param array<string, mixed> $pivotMapConfiguration
     */
    private static function readValidatedMapKey(array $pivotMapConfiguration, string $mapKey): mixed
    {
        return $pivotMapConfiguration[$mapKey] ?? throw new LogicException(sprintf('A map accepted by PivotMapConfigurationValidator holds "%s".', $mapKey));
    }

    /**
     * @param array<string, mixed> $pivotMapConfiguration
     */
    private static function readCustomMessage(array $pivotMapConfiguration): ?string
    {
        $customMessage = $pivotMapConfiguration['custom_message'] ?? null;
        if (null !== $customMessage && !is_string($customMessage)) {
            throw new LogicException('A map accepted by PivotMapConfigurationValidator holds a custom message that is a string.');
        }

        return $customMessage;
    }

    private function appendTimeRule(MapDefinition $mapDefinition, mixed $timeRule): void
    {
        if (!is_array($timeRule)) {
            throw new LogicException('A time rule accepted by PivotMapConfigurationValidator is an object.');
        }

        $days = $timeRule['days'] ?? [];
        if (!is_array($days) || !array_is_list($days) || [] === $days) {
            throw new LogicException('A time rule accepted by PivotMapConfigurationValidator holds a list of at least one day.');
        }

        if (array_key_exists('timeSlots', $timeRule)) {
            $mapDefinition->appendTimeRule($days, TimeRuleMode::TimeSlots, self::readValidatedTimeSlots($timeRule['timeSlots']));

            return;
        }

        $startTime = $timeRule['startTime'] ?? throw new LogicException('A time rule accepted by PivotMapConfigurationValidator holds "startTime".');
        $mode = TimeRuleMode::fromPivotStartTime($startTime);

        $timeSlots = match ($mode) {
            TimeRuleMode::TimeSlots => self::readValidatedTimeSlots([$timeRule]),
            TimeRuleMode::OpenAllDay, TimeRuleMode::ClosedAllDay => [],
        };
        $mapDefinition->appendTimeRule($days, $mode, $timeSlots);
    }

    /**
     * @return list<array{startTime: string, endTime: string}>
     */
    private static function readValidatedTimeSlots(mixed $rawTimeSlots): array
    {
        if (!is_array($rawTimeSlots) || [] === $rawTimeSlots) {
            throw new LogicException('A time rule accepted by PivotMapConfigurationValidator holds at least one time slot.');
        }

        $timeSlots = [];
        foreach ($rawTimeSlots as $rawTimeSlot) {
            $timeSlots[] = [
                'startTime' => $rawTimeSlot['startTime'] ?? throw new LogicException('A time slot accepted by PivotMapConfigurationValidator holds "startTime".'),
                'endTime' => $rawTimeSlot['endTime'] ?? throw new LogicException('A time slot accepted by PivotMapConfigurationValidator holds "endTime".'),
            ];
        }

        return $timeSlots;
    }

    private function appendGeolocatedObject(MapDefinition $mapDefinition, mixed $object): void
    {
        if (!is_array($object)) {
            throw new LogicException('A geolocated object accepted by PivotMapConfigurationValidator is an object.');
        }

        $name = $object['name'] ?? null;
        if (!is_string($name)) {
            throw new LogicException('A geolocated object accepted by PivotMapConfigurationValidator holds a name.');
        }

        $mapDefinition->appendGeolocatedObject(
            name: $name,
            url: $object['url'] ?? null,
            queryParameters: $object['query_params'] ?? null,
            latitudeJsonPath: $object['latitude_json_path'] ?? null,
            longitudeJsonPath: $object['longitude_json_path'] ?? null,
            sandboxEnabled: (bool) ($object['enable_sandbox'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function timeRuleToPivot(TimeRuleDefinition $timeRule): array
    {
        $pivotTimeRule = ['days' => $timeRule->getDays()];

        return match ($timeRule->getMode()) {
            TimeRuleMode::TimeSlots => [...$pivotTimeRule, ...$this->timeSlotsToPivot($timeRule->getTimeSlots())],
            TimeRuleMode::OpenAllDay => [...$pivotTimeRule, 'startTime' => TimeRule::OPEN_KEYWORD],
            TimeRuleMode::ClosedAllDay => [...$pivotTimeRule, 'startTime' => TimeRule::CLOSED_KEYWORD],
        };
    }

    /**
     * @param list<array{startTime: string, endTime: string}> $timeSlots
     * @return array<string, mixed>
     */
    private function timeSlotsToPivot(array $timeSlots): array
    {
        // A single slot keeps the historical startTime/endTime shape, where json mode still reads an overnight slot (22:00-06:00) as a closed rule, as older rows may hold.
        if (1 === count($timeSlots)) {
            return ['startTime' => $timeSlots[0]['startTime'], 'endTime' => $timeSlots[0]['endTime']];
        }

        return ['timeSlots' => $timeSlots];
    }

    /**
     * @return array<string, mixed>
     */
    private function geolocatedObjectToPivot(GeolocatedObjectDefinition $geolocatedObject): array
    {
        $pivotObject = ['name' => $geolocatedObject->getName()];

        if (null !== $geolocatedObject->getUrl()) {
            $pivotObject['url'] = $geolocatedObject->getUrl();
        }
        // Rows stored before the import was strict may hold an empty list, which json mode reads like a missing key.
        if (null !== $geolocatedObject->getQueryParameters() && [] !== $geolocatedObject->getQueryParameters()) {
            $pivotObject['query_params'] = $geolocatedObject->getQueryParameters();
        }
        if (null !== $geolocatedObject->getLatitudeJsonPath()) {
            $pivotObject['latitude_json_path'] = $geolocatedObject->getLatitudeJsonPath();
        }
        if (null !== $geolocatedObject->getLongitudeJsonPath()) {
            $pivotObject['longitude_json_path'] = $geolocatedObject->getLongitudeJsonPath();
        }

        $pivotObject['enable_sandbox'] = $geolocatedObject->isSandboxEnabled();

        return $pivotObject;
    }
}
