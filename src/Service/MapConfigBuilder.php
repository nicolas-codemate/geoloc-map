<?php

declare(strict_types=1);


namespace App\Service;

use App\Exception\InvalidDayMatcherException;
use App\Exception\InvalidTimeRangeException;
use App\Exception\MapConfigNotFoundException;
use App\Model\Coordinates;
use App\Model\DayMatcher;
use App\Model\GeolocatableObject;
use App\Model\GeolocatableObjectDefinitionFingerprint;
use App\Model\MapConfig;
use App\Model\MapConfigInterface;
use App\Model\TimeRange;
use App\Model\TimeRangeContainer;
use App\Model\TimeSlot;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

readonly class MapConfigBuilder
{
    public function __construct(
        private MapConfigurationSourceInterface $mapConfigurationSource,
        private HttpClientInterface $httpClient,
        private FrenchHolidayCalculator $holidayCalculator,
        private LoggerInterface $logger,
    ) {
    }

    public function buildMapConfig(string $mapName): MapConfigInterface
    {
        $config = $this->mapConfigurationSource->findByMapName($mapName);
        if (null === $config) {
            throw new MapConfigNotFoundException($mapName);
        }


        $objects = [];
        foreach ($config['objects'] ?? [] as $object) {
            $definitionArguments = [
                'name' => $object['name'] ?? '',
                'url' => $object['url'] ?? '',
                'method' => 'GET',
                'queryParams' => $object['query_params'] ?? [],
                'latitudeJsonPath' => $object['latitude_json_path'] ?? '',
                'longitudeJsonPath' => $object['longitude_json_path'] ?? '',
                'sandbox' => isset($object['enable_sandbox']) && $object['enable_sandbox'],
            ];

            $objects[] = new GeolocatableObject(
                ...$definitionArguments,
                httpClient: $this->httpClient,
                definitionFingerprint: GeolocatableObjectDefinitionFingerprint::compute($mapName, $definitionArguments),
            );
        }

        $timeRanges = $this->buildTimeRanges($config['time_ranges'] ?? [], $mapName);

        $customMessage = isset($config['custom_message']) && is_string($config['custom_message'])
            ? $config['custom_message']
            : MapConfig::DEFAULT_CUSTOM_MESSAGE;

        return new MapConfig(
            $mapName,
            new Coordinates(
                latitude: $config['default_latitude'] ?? MapConfig::DEFAULT_COORDINATE,
                longitude: $config['default_longitude'] ?? MapConfig::DEFAULT_COORDINATE
            ),
            $config['default_zoom_level'] ?? MapConfig::DEFAULT_ZOOM_LEVEL,
            $config['refresh_interval'] ?? MapConfig::DEFAULT_REFRESH_INTERVAL,
            $this->readLastKnownPositionMaxAge($config, $mapName),
            new TimeRangeContainer(
                $this->holidayCalculator,
                ...array_values($timeRanges),
            ),
            $customMessage,
            ...$objects,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function readLastKnownPositionMaxAge(array $config, string $mapName): int
    {
        $maxAge = $config['last_known_position_max_age'] ?? null;
        if (null === $maxAge) {
            return MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE;
        }

        if (is_int($maxAge) && $maxAge >= 0 && $maxAge <= LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS) {
            return $maxAge;
        }

        $this->logger->warning(sprintf(
            'Map "%s": "last_known_position_max_age" must be a whole number of seconds from 0 to %d, the default of %d seconds is used',
            $mapName,
            LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS,
            MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE,
        ), ['map_name' => $mapName]);

        return MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE;
    }

    /**
     * @param mixed $pivotTimeRanges the "time_ranges" value of one map in pivot format
     * @return array<int, TimeRange> keyed by the index of the rule in the pivot format, skipped rules leave a hole
     */
    public function buildTimeRanges(mixed $pivotTimeRanges, string $mapName): array
    {
        if (!is_array($pivotTimeRanges)) {
            return [];
        }

        $timeRanges = [];
        foreach ($pivotTimeRanges as $index => $timeRange) {
            try {
                $dayMatchers = $this->parseDayMatchers($timeRange['days'] ?? []);

                if (empty($dayMatchers)) {
                    $this->logger->warning("Time range at index {$index} has no valid days, skipping", [
                        'map_name' => $mapName,
                        'time_range' => $timeRange,
                    ]);
                    continue;
                }

                if (array_key_exists('start', $timeRange) || array_key_exists('end', $timeRange)) {
                    $this->logger->warning("Time range at index {$index} uses \"start\"/\"end\" keys, which are ignored; use \"startTime\"/\"endTime\"", [
                        'map_name' => $mapName,
                        'time_range' => $timeRange,
                    ]);
                }

                if (array_key_exists('timeSlots', $timeRange)) {
                    if (array_key_exists('startTime', $timeRange) || array_key_exists('endTime', $timeRange)) {
                        $this->logger->warning("Time range at index {$index} has both \"timeSlots\" and \"startTime\"/\"endTime\"; \"timeSlots\" is used", [
                            'map_name' => $mapName,
                            'time_range' => $timeRange,
                        ]);
                    }

                    $timeSlots = $this->parseTimeSlots($timeRange['timeSlots'], $index, $mapName);

                    if ([] === $timeSlots) {
                        $this->logger->warning("Time range at index {$index} has no valid time slot, skipping", [
                            'map_name' => $mapName,
                            'time_range' => $timeRange,
                        ]);
                        continue;
                    }

                    $timeRanges[$index] = new TimeRange(dayMatchers: $dayMatchers, timeSlots: $timeSlots);
                    continue;
                }

                $startTime = $timeRange['startTime'] ?? TimeRange::DEFAULT_START_TIME;
                $endTime = $timeRange['endTime'] ?? TimeRange::DEFAULT_END_TIME;

                $timeRanges[$index] = new TimeRange(
                    dayMatchers: $dayMatchers,
                    startTime: $startTime,
                    endTime: $endTime,
                );
            } catch (\Throwable $e) {
                $this->logger->error("Failed to parse time range at index {$index}, skipping", [
                    'map_name' => $mapName,
                    'time_range' => $timeRange,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $timeRanges;
    }

    /**
     * @return list<TimeSlot>
     */
    private function parseTimeSlots(mixed $rawTimeSlots, int|string $index, string $mapName): array
    {
        if (!is_array($rawTimeSlots)) {
            return [];
        }

        $keptTimeSlots = [];

        foreach ($rawTimeSlots as $rawTimeSlot) {
            if (!is_array($rawTimeSlot) || !is_string($rawTimeSlot['startTime'] ?? null) || !is_string($rawTimeSlot['endTime'] ?? null)) {
                $this->logger->warning("Time range at index {$index} has a time slot without string \"startTime\" and \"endTime\", skipping it", [
                    'map_name' => $mapName,
                    'time_slot' => $rawTimeSlot,
                ]);
                continue;
            }

            $timeSlot = new TimeSlot($rawTimeSlot['startTime'], $rawTimeSlot['endTime']);

            try {
                $timeSlot->assertValidAlongside($keptTimeSlots);
            } catch (InvalidTimeRangeException $e) {
                $this->logger->warning("Time range at index {$index} has an invalid or overlapping time slot, skipping it", [
                    'map_name' => $mapName,
                    'time_slot' => $rawTimeSlot,
                    'exception' => $e->getMessage(),
                ]);
                continue;
            }

            $keptTimeSlots[] = $timeSlot;
        }

        return $keptTimeSlots;
    }

    /**
     * @param array<int, string> $days
     * @return array<int, DayMatcher>
     */
    private function parseDayMatchers(array $days): array
    {
        $dayMatchers = [];

        foreach ($days as $day) {
            try {
                $dayMatchers[] = DayMatcher::fromString($day);
            } catch (InvalidDayMatcherException $e) {
                $this->logger->warning("Invalid day format: {$day}", [
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $dayMatchers;
    }

}
