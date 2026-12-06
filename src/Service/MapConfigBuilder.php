<?php

declare(strict_types=1);


namespace App\Service;

use App\Exception\InvalidDayMatcherException;
use App\Exception\InvalidTimeRangeException;
use App\Exception\MapConfigNotFoundException;
use App\Model\Coordinates;
use App\Model\DayMatcher;
use App\Model\GeolocatableObject;
use App\Model\MapConfig;
use App\Model\MapConfigInterface;
use App\Model\TimeRange;
use App\Model\TimeRangeContainer;
use App\Model\TimeSlot;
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
            $objects[] = new GeolocatableObject(
                name: $object['name'] ?? '',
                url: $object['url'] ?? '',
                method: 'GET',
                queryParams: $object['query_params'] ?? [],
                latitudeJsonPath: $object['latitude_json_path'] ?? '',
                longitudeJsonPath: $object['longitude_json_path'] ?? '',
                httpClient: $this->httpClient,
                sandbox: isset($object['enable_sandbox']) && $object['enable_sandbox']
            );
        }

        $timeRanges = [];
        if (isset($config['time_ranges']) && is_array($config['time_ranges'])) {
            foreach ($config['time_ranges'] as $index => $timeRange) {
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

                        $timeRanges[] = new TimeRange(dayMatchers: $dayMatchers, timeSlots: $timeSlots);
                        continue;
                    }

                    $startTime = $timeRange['startTime'] ?? '00:00';
                    $endTime = $timeRange['endTime'] ?? '23:59';

                    $timeRanges[] = new TimeRange(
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
        }

        $customMessage = isset($config['custom_message']) && is_string($config['custom_message'])
            ? $config['custom_message']
            : MapConfig::DEFAULT_CUSTOM_MESSAGE;

        return new MapConfig(
            $mapName,
            new Coordinates(
                latitude: $config['default_latitude'] ?? 0.,
                longitude: $config['default_longitude'] ?? 0.
            ),
            $config['default_zoom_level'] ?? 12,
            $config['refresh_interval'] ?? 5000,
            new TimeRangeContainer(
                $this->holidayCalculator,
                ...$timeRanges,
            ),
            $customMessage,
            ...$objects,
        );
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
                $timeSlot->assertValid();
            } catch (InvalidTimeRangeException $e) {
                $this->logger->warning("Time range at index {$index} has an invalid time slot, skipping it", [
                    'map_name' => $mapName,
                    'time_slot' => $rawTimeSlot,
                    'exception' => $e->getMessage(),
                ]);
                continue;
            }

            foreach ($keptTimeSlots as $keptTimeSlot) {
                if ($keptTimeSlot->overlaps($timeSlot)) {
                    $this->logger->warning("Time range at index {$index} has a time slot overlapping an earlier one, skipping it", [
                        'map_name' => $mapName,
                        'time_slot' => $rawTimeSlot,
                    ]);
                    continue 2;
                }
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
