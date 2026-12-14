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
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

readonly class MapConfigBuilder
{
    public const int SOURCE_TIMEOUT_IN_SECONDS = 5;

    public function __construct(
        private MapConfigurationSourceInterface $mapConfigurationSource,
        private HttpClientInterface $httpClient,
        private FrenchHolidayCalculator $holidayCalculator,
        private LoggerInterface $logger,
        private PivotMapConfigurationValidator $pivotMapConfigurationValidator,
        private ClockInterface $clock,
    ) {
    }

    public function buildMapConfig(string $mapName): MapConfigInterface
    {
        // Read before the pivot: an answer is then never recorded under a revision newer than the source it came from.
        $sourceRevisionsByObjectName = $this->mapConfigurationSource->findSourceRevisionsByMapName($mapName);

        $config = $this->mapConfigurationSource->findByMapName($mapName);
        if (null === $config) {
            throw new MapConfigNotFoundException($mapName);
        }

        $reading = $this->pivotMapConfigurationValidator->readMapTolerantly($config, $mapName);
        $this->logWarnings($reading->warnings, $mapName);
        $normalizedConfig = $reading->normalizedValue;

        $sourceHttpClient = $this->httpClient->withOptions([
            'timeout' => self::SOURCE_TIMEOUT_IN_SECONDS,
            'max_duration' => self::SOURCE_TIMEOUT_IN_SECONDS,
        ]);

        $objects = [];
        foreach ($normalizedConfig['objects'] as $object) {
            $definitionArguments = [
                'name' => $object['name'],
                'url' => $object['url'] ?? '',
                'method' => 'GET',
                'queryParams' => $object['query_params'] ?? [],
                'latitudeJsonPath' => $object['latitude_json_path'] ?? '',
                'longitudeJsonPath' => $object['longitude_json_path'] ?? '',
                'sandbox' => $object['enable_sandbox'] ?? false,
            ];

            $objects[] = GeolocatableObject::fromDefinition($mapName, $definitionArguments, $sourceHttpClient, $this->clock, $sourceRevisionsByObjectName[$object['name']] ?? null);
        }

        $timeRanges = $this->buildTimeRangesFromNormalizedRules($normalizedConfig['time_ranges'] ?? [], $mapName);

        return new MapConfig(
            $mapName,
            new Coordinates(
                latitude: Coordinates::roundDefaultCoordinate((float) $normalizedConfig['default_latitude']),
                longitude: Coordinates::roundDefaultCoordinate((float) $normalizedConfig['default_longitude']),
            ),
            $normalizedConfig['default_zoom_level'],
            $normalizedConfig['refresh_interval'],
            $normalizedConfig['last_known_position_max_age'],
            new TimeRangeContainer(
                $this->holidayCalculator,
                ...array_values($timeRanges),
            ),
            $normalizedConfig['custom_message'] ?? null,
            $this->mapConfigurationSource->findManualClosureByMapName($mapName),
            ...$objects,
        );
    }

    /**
     * @param mixed $pivotTimeRanges the "time_ranges" value of one map in pivot format
     * @return array<int, TimeRange> keyed by the index of the rule in the pivot format, skipped rules leave a hole
     */
    public function buildTimeRanges(mixed $pivotTimeRanges, string $mapName): array
    {
        $reading = $this->pivotMapConfigurationValidator->readTimeRangesTolerantly($pivotTimeRanges, $mapName);
        $this->logWarnings($reading->warnings, $mapName);

        return $this->buildTimeRangesFromNormalizedRules($reading->normalizedValue, $mapName);
    }

    /**
     * @param list<string> $warnings
     */
    private function logWarnings(array $warnings, string $mapName): void
    {
        foreach ($warnings as $warning) {
            $this->logger->warning($warning, ['map_name' => $mapName]);
        }
    }

    /**
     * @param array<int|string, mixed> $normalizedRules
     * @return array<int, TimeRange>
     */
    private function buildTimeRangesFromNormalizedRules(array $normalizedRules, string $mapName): array
    {
        $timeRanges = [];
        foreach ($normalizedRules as $index => $normalizedRule) {
            try {
                $timeRanges[(int) $index] = $this->buildTimeRange($normalizedRule);
            } catch (InvalidTimeRangeException|InvalidDayMatcherException $exception) {
                $this->logger->warning(
                    sprintf(
                        '%s, time_ranges[%s] : %s La règle est ignorée.',
                        PivotMapConfigurationValidator::describeMapByName($mapName),
                        $index,
                        $exception->getMessage(),
                    ),
                    ['map_name' => $mapName],
                );
            }
        }

        return $timeRanges;
    }

    /**
     * @param array<string, mixed> $normalizedRule
     */
    private function buildTimeRange(array $normalizedRule): TimeRange
    {
        $dayMatchers = array_map(DayMatcher::fromString(...), $normalizedRule['days']);

        if (array_key_exists('timeSlots', $normalizedRule)) {
            $timeSlots = array_values(array_map(
                static fn(array $timeSlot): TimeSlot => new TimeSlot($timeSlot['startTime'], $timeSlot['endTime']),
                $normalizedRule['timeSlots'],
            ));

            return TimeRange::fromTimeSlots($dayMatchers, $timeSlots);
        }

        return TimeRange::fromStartTimeAndEndTime(
            dayMatchers: $dayMatchers,
            startTime: $normalizedRule['startTime'] ?? TimeRange::DEFAULT_START_TIME,
            endTime: $normalizedRule['endTime'] ?? TimeRange::DEFAULT_END_TIME,
        );
    }
}
