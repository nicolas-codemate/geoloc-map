<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Entity\TimeRuleDefinition;
use App\Enum\TimeRuleMode;
use App\Model\MapConfig;
use App\Model\TimeRange;
use DateTimeImmutable;

/**
 * Skipped time rules and custom message follow MapConfigBuilder, so a converted map is served like its pivot input.
 * Objects must already be valid: MapConfigBuilder drops an object that breaks a rule, the conversion keeps it.
 */
final readonly class MapDefinitionConverter
{
    /**
     * @param array<string, mixed> $pivotMapConfiguration one map accepted by PivotMapConfigurationValidator
     */
    public function toMapDefinition(array $pivotMapConfiguration, DateTimeImmutable $createdAt): MapDefinition
    {
        $customMessage = $pivotMapConfiguration['custom_message'] ?? null;

        $mapDefinition = new MapDefinition(
            name: $pivotMapConfiguration['mapName'],
            defaultLatitude: (float) ($pivotMapConfiguration['default_latitude'] ?? MapConfig::DEFAULT_COORDINATE),
            defaultLongitude: (float) ($pivotMapConfiguration['default_longitude'] ?? MapConfig::DEFAULT_COORDINATE),
            defaultZoomLevel: $pivotMapConfiguration['default_zoom_level'] ?? MapConfig::DEFAULT_ZOOM_LEVEL,
            refreshInterval: $pivotMapConfiguration['refresh_interval'] ?? MapConfig::DEFAULT_REFRESH_INTERVAL,
            lastKnownPositionMaxAge: $pivotMapConfiguration['last_known_position_max_age'] ?? MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE,
            customMessage: is_string($customMessage) ? $customMessage : null,
            createdAt: $createdAt,
        );

        $timeRanges = $pivotMapConfiguration['time_ranges'] ?? [];
        if (is_array($timeRanges)) {
            foreach ($timeRanges as $timeRange) {
                $this->appendTimeRule($mapDefinition, $timeRange);
            }
        }

        foreach ($pivotMapConfiguration['objects'] ?? [] as $object) {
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

    private function appendTimeRule(MapDefinition $mapDefinition, mixed $timeRange): void
    {
        if (!is_array($timeRange)) {
            return;
        }

        $days = $timeRange['days'] ?? [];
        if ([] === $days) {
            return;
        }

        if (array_key_exists('timeSlots', $timeRange)) {
            $timeSlots = [];
            foreach ($timeRange['timeSlots'] as $rawTimeSlot) {
                $timeSlots[] = ['startTime' => $rawTimeSlot['startTime'], 'endTime' => $rawTimeSlot['endTime']];
            }
            $mapDefinition->appendTimeRule($days, TimeRuleMode::TimeSlots, $timeSlots);

            return;
        }

        $startTime = $timeRange['startTime'] ?? TimeRange::DEFAULT_START_TIME;

        if (TimeRange::OPEN_KEYWORD === $startTime) {
            $mapDefinition->appendTimeRule($days, TimeRuleMode::OpenAllDay, []);

            return;
        }

        if (TimeRange::CLOSED_KEYWORD === $startTime) {
            $mapDefinition->appendTimeRule($days, TimeRuleMode::ClosedAllDay, []);

            return;
        }

        $endTime = $timeRange['endTime'] ?? TimeRange::DEFAULT_END_TIME;
        $mapDefinition->appendTimeRule($days, TimeRuleMode::TimeSlots, [['startTime' => $startTime, 'endTime' => $endTime]]);
    }

    private function appendGeolocatedObject(MapDefinition $mapDefinition, mixed $object): void
    {
        if (!is_array($object)) {
            $mapDefinition->appendGeolocatedObject('', null, null, null, null, false);

            return;
        }

        $mapDefinition->appendGeolocatedObject(
            name: $object['name'] ?? '',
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
        $pivotTimeRange = ['days' => $timeRule->getDays()];

        return match ($timeRule->getMode()) {
            TimeRuleMode::TimeSlots => [...$pivotTimeRange, ...$this->timeSlotsToPivot($timeRule->getTimeSlots())],
            TimeRuleMode::OpenAllDay => [...$pivotTimeRange, 'startTime' => TimeRange::OPEN_KEYWORD],
            TimeRuleMode::ClosedAllDay => [...$pivotTimeRange, 'startTime' => TimeRange::CLOSED_KEYWORD],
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
