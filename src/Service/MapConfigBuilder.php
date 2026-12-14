<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\InvalidDayMatcherException;
use App\Exception\InvalidTimeRuleException;
use App\Exception\MapConfigNotFoundException;
use App\Model\Coordinates;
use App\Model\DayMatcher;
use App\Model\GeolocatedObject;
use App\Model\MapConfig;
use App\Model\MapConfigInterface;
use App\Model\TimeRule;
use App\Model\TimeRuleContainer;
use App\Model\TimeSlot;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @phpstan-type MapReading array{normalizedMapConfiguration: array<int|string, mixed>, timeRules: array<int, TimeRule>}
 */
class MapConfigBuilder
{
    public const int SOURCE_TIMEOUT_IN_SECONDS = 5;

    /**
     * Kept only for a source frozen until restart (json mode): reading such a map again for each visitor and each refresh
     * would write the same warnings again. A database map is read at each request, so a renamed or deleted map leaves nothing in memory.
     *
     * @var array<string, MapReading>
     */
    private array $mapReadingsOfTheFrozenSourceByMapName = [];

    public function __construct(
        private readonly MapConfigurationSourceInterface $mapConfigurationSource,
        private readonly HttpClientInterface $httpClient,
        private readonly FrenchHolidayCalculator $holidayCalculator,
        private readonly LoggerInterface $logger,
        private readonly PivotMapConfigurationValidator $pivotMapConfigurationValidator,
        private readonly ClockInterface $clock,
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

        $mapReading = $this->readMap($mapName, $config);
        $normalizedConfig = $mapReading['normalizedMapConfiguration'];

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

            $objects[] = GeolocatedObject::fromDefinition($mapName, $definitionArguments, $sourceHttpClient, $this->clock, $sourceRevisionsByObjectName[$object['name']] ?? null);
        }

        return new MapConfig(
            $mapName,
            new Coordinates(
                latitude: Coordinates::roundDefaultCoordinate((float) $normalizedConfig['default_latitude']),
                longitude: Coordinates::roundDefaultCoordinate((float) $normalizedConfig['default_longitude']),
            ),
            $normalizedConfig['default_zoom_level'],
            $normalizedConfig['refresh_interval'],
            $normalizedConfig['last_known_position_max_age'],
            new TimeRuleContainer(
                $this->holidayCalculator,
                ...array_values($mapReading['timeRules']),
            ),
            $normalizedConfig['custom_message'] ?? null,
            $this->mapConfigurationSource->findManualClosureByMapName($mapName),
            ...$objects,
        );
    }

    /**
     * @param mixed $pivotTimeRules the "time_ranges" value of one map in pivot format
     * @return array<int, TimeRule> keyed by the index of the rule in the pivot format, skipped rules leave a hole
     */
    public function buildTimeRules(mixed $pivotTimeRules, string $mapName): array
    {
        $readingResult = $this->pivotMapConfigurationValidator->readTimeRulesTolerantly($pivotTimeRules, $mapName);
        $this->logWarnings($readingResult->warnings, $mapName);

        return $this->buildTimeRulesFromNormalizedRules($readingResult->normalizedValue, $mapName);
    }

    /**
     * @param array<string, mixed> $rawMapConfiguration
     *
     * @return MapReading
     */
    private function readMap(string $mapName, array $rawMapConfiguration): array
    {
        if (!$this->mapConfigurationSource->isFrozenUntilRestart()) {
            return $this->readMapConfiguration($mapName, $rawMapConfiguration);
        }

        return $this->mapReadingsOfTheFrozenSourceByMapName[$mapName] ??= $this->readMapConfiguration($mapName, $rawMapConfiguration);
    }

    /**
     * @param array<string, mixed> $rawMapConfiguration
     *
     * @return MapReading
     */
    private function readMapConfiguration(string $mapName, array $rawMapConfiguration): array
    {
        $readingResult = $this->pivotMapConfigurationValidator->readMapTolerantly($rawMapConfiguration, $mapName);
        $this->logWarnings($readingResult->warnings, $mapName);
        $normalizedMapConfiguration = $readingResult->normalizedValue;

        return [
            'normalizedMapConfiguration' => $normalizedMapConfiguration,
            'timeRules' => $this->buildTimeRulesFromNormalizedRules($normalizedMapConfiguration['time_ranges'] ?? [], $mapName),
        ];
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
     * @return array<int, TimeRule>
     */
    private function buildTimeRulesFromNormalizedRules(array $normalizedRules, string $mapName): array
    {
        $timeRules = [];
        foreach ($normalizedRules as $index => $normalizedRule) {
            try {
                $timeRules[(int) $index] = $this->buildTimeRule($normalizedRule);
            } catch (InvalidTimeRuleException|InvalidDayMatcherException $exception) {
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

        return $timeRules;
    }

    /**
     * @param array<string, mixed> $normalizedRule
     */
    private function buildTimeRule(array $normalizedRule): TimeRule
    {
        $dayMatchers = array_map(DayMatcher::fromString(...), $normalizedRule['days']);

        if (array_key_exists('timeSlots', $normalizedRule)) {
            $timeSlots = array_values(array_map(
                static fn(array $timeSlot): TimeSlot => new TimeSlot($timeSlot['startTime'], $timeSlot['endTime']),
                $normalizedRule['timeSlots'],
            ));

            return TimeRule::fromTimeSlots($dayMatchers, $timeSlots);
        }

        return TimeRule::fromStartTimeAndEndTime(
            dayMatchers: $dayMatchers,
            startTime: $normalizedRule['startTime'] ?? TimeRule::DEFAULT_START_TIME,
            endTime: $normalizedRule['endTime'] ?? TimeRule::DEFAULT_END_TIME,
        );
    }
}
