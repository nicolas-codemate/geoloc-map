<?php

declare(strict_types=1);


namespace App\Twig\Components;

use App\Enum\GeolocationSourceFailure;
use App\Enum\ScheduleChangeDirection;
use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\Exception\MapConfigNotFoundException;
use App\Model\Coordinates;
use App\Model\GeolocatableObjectInterface;
use App\Model\ManualClosure;
use App\Model\MapConfig;
use App\Model\MapConfigInterface;
use App\Model\MapScheduleChange;
use App\Security\GeolocationSourceUrlRedactor;
use App\Security\ThrowableLogDescriber;
use App\Service\GeolocationSourceStatusStore;
use App\Service\MapConfigBuilder;
use App\Service\MapScheduleStateCalculator;
use App\Service\MapScheduleStateDescriber;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\RefreshIntervalRequirements;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockAwareTrait;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\Map\Bridge\Leaflet\LeafletOptions;
use Symfony\UX\Map\Bridge\Leaflet\Option\TileLayer;
use Symfony\UX\Map\Bridge\Leaflet\Option\ZoomControlOptions;
use Symfony\UX\Map\InfoWindow;
use Symfony\UX\Map\Live\ComponentWithMapTrait;
use Symfony\UX\Map\Map;
use Symfony\UX\Map\Marker;
use Symfony\UX\Map\Point;
use Throwable;

#[AsLiveComponent]
final class MapLive
{
    use DefaultActionTrait;
    use ComponentWithMapTrait;
    use ClockAwareTrait;

    private const string POSITION_CACHE_KEY_PREFIX = 'geoloc_position_';
    private const string LAST_KNOWN_CACHE_KEY_PREFIX = 'geoloc_last_known_';
    private const string NEXT_OPENING_CACHE_KEY_PREFIX = 'geoloc_next_opening_';
    private const string OPENING_AFTER_MANUAL_CLOSURE_CACHE_KEY_PREFIX = 'geoloc_opening_after_closure_';
    private const int NEXT_OPENING_SEARCH_RETRY_IN_SECONDS = 60;

    #[LiveProp]
    public ?string $mapName = null;
    #[LiveProp]
    public ?int $height = null;
    #[LiveProp]
    public ?int $refreshInterval = null;
    #[LiveProp]
    public bool $hasMarkers = true;
    #[LiveProp]
    public bool $isLoading = true;
    #[LiveProp]
    public string $customMessage = MapConfig::DEFAULT_CUSTOM_MESSAGE;
    #[LiveProp]
    public ?string $closingNotice = null;

    public function __construct(
        private readonly MapConfigBuilder $mapConfigBuilder,
        private readonly MapScheduleStateCalculator $mapScheduleStateCalculator,
        private readonly MapScheduleStateDescriber $mapScheduleStateDescriber,
        private readonly LoggerInterface $logger,
        #[Target('geolocated_objects')]
        private readonly CacheItemPoolInterface $geolocatedObjectsCache,
        private readonly GeolocationSourceStatusStore $geolocationSourceStatusStore,
    ) {
    }

    protected function instantiateMap(): Map
    {
        assert($this->mapName !== null, 'mapName must be set');
        $mapConfig = $this->mapConfigBuilder->buildMapConfig($this->mapName);

        $this->refreshInterval = $mapConfig->refreshInterval;
        $this->customMessage = $mapConfig->customMessage;

        $map = new Map('default')
            ->center(
                new Point(
                    latitude: $mapConfig->defaultCoordinates->latitude,
                    longitude: $mapConfig->defaultCoordinates->longitude,
                )
            )
            ->zoom($mapConfig->defaultZoomLevel)
            ->fitBoundsToMarkers(false) // will handle this manually in javascript. See assets/controllers/map_controller.js
            ->options(
                new LeafletOptions()
                    ->zoomControlOptions(new ZoomControlOptions(zoomInTitle: 'Zoomer', zoomOutTitle: 'Dézoomer'))
                    ->tileLayer(
                        new TileLayer(
                            url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                            attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
                            options: ['maxZoom' => 19]
                        )
                    )
            );

        $now = $this->now();
        $this->closingNotice = $this->buildClosingNotice($mapConfig, $now);

        $hasNoSourceToWaitFor = null !== $this->closingNotice || [] === $mapConfig->geolocatableObjects;
        if ($hasNoSourceToWaitFor) {
            $this->hasMarkers = false;
            $this->isLoading = false;
        }

        return $map;
    }

    #[LiveAction]
    public function refreshMap(): void
    {
        assert($this->mapName !== null, 'mapName must be set');
        $map = $this->getMap();

        // Taken before the definitions are read, so an answer of a source the administration replaced since is not recorded.
        $definitionReadAt = $this->now();
        try {
            $mapConfig = $this->mapConfigBuilder->buildMapConfig($this->mapName);
        } catch (MapConfigNotFoundException) {
            $this->logger->info(sprintf('Map config "%s" not found on refresh, showing no data.', $this->mapName));
            $map->removeAllMarkers();
            $this->hasMarkers = false;
            $this->customMessage = MapConfig::DEFAULT_CUSTOM_MESSAGE;
            $this->closingNotice = null;
            $this->isLoading = false;

            return;
        }

        $this->customMessage = $mapConfig->customMessage;
        $now = $this->now();
        $this->closingNotice = $this->buildClosingNotice($mapConfig, $now);
        $this->removeMarkersOfUnconfiguredObjects($map, $mapConfig);
        $this->fetchGeolocationData($map, $mapConfig, $definitionReadAt);
        $this->isLoading = false;
    }

    private function removeMarkersOfUnconfiguredObjects(Map $map, MapConfigInterface $mapConfig): void
    {
        $configuredObjectNames = array_map(
            static fn(GeolocatableObjectInterface $geolocatableObject): string => $geolocatableObject->name,
            $mapConfig->geolocatableObjects,
        );

        foreach ($map->toArray()['markers'] as $marker) {
            if (!in_array($marker['id'], $configuredObjectNames, true)) {
                $map->removeMarker($marker['id']);
            }
        }
    }

    private function fetchGeolocationData(Map $map, MapConfigInterface $mapConfig, DateTimeImmutable $definitionReadAt): void
    {
        if (null !== $this->closingNotice) {
            $this->hasMarkers = false;
            $this->logger->info(sprintf('Outside its time rules: %s', $mapConfig->timeRangeContainer));

            return;
        }

        $coordinatesByObjectIndex = $this->findCoordinatesOfEveryObject($mapConfig, $definitionReadAt);

        $locatedObjectsCount = 0;
        foreach ($mapConfig->geolocatableObjects as $objectIndex => $geolocatableObject) {
            $coordinates = $coordinatesByObjectIndex[$objectIndex];
            if (null === $coordinates) {
                $map->removeMarker($geolocatableObject->name);

                continue;
            }

            $map
                ->removeMarker($geolocatableObject->name)
                ->addMarker(
                    new Marker(
                        position: new Point(
                            latitude: $coordinates->latitude,
                            longitude: $coordinates->longitude,
                        ),
                        title: $geolocatableObject->name,
                        infoWindow: new InfoWindow(
                            content: sprintf('<h4>%s</h4>', htmlspecialchars($geolocatableObject->name, ENT_QUOTES | ENT_SUBSTITUTE)),
                            opened: false, // manage opening in javascript
                        ),
                        id: $geolocatableObject->name
                    )
                );
            ++$locatedObjectsCount;
        }

        $this->hasMarkers = $locatedObjectsCount > 0;
    }

    public function hasConfiguredCustomMessage(): bool
    {
        return '' !== trim($this->customMessage) && MapConfig::DEFAULT_CUSTOM_MESSAGE !== $this->customMessage;
    }

    private function buildClosingNotice(MapConfigInterface $mapConfig, DateTimeImmutable $now): ?string
    {
        $manualClosure = $mapConfig->manualClosure;
        if (null !== $manualClosure && $manualClosure->isActiveAt($now)) {
            return $this->mapScheduleStateDescriber->describeClosedMap($this->findOpeningAfterManualClosure($mapConfig, $manualClosure), $now);
        }

        if ($this->mapScheduleStateCalculator->isOpen($mapConfig->timeRangeContainer, $now)) {
            return null;
        }

        return $this->mapScheduleStateDescriber->describeClosedMap($this->findNextOpening($mapConfig, $now), $now);
    }

    /**
     * The map opens again at the end of the closure when its time rules are open then, otherwise at their next opening.
     */
    private function findOpeningAfterManualClosure(MapConfigInterface $mapConfig, ManualClosure $manualClosure): ?MapScheduleChange
    {
        $reopensAt = $manualClosure->reopensAt;
        if (null === $reopensAt) {
            return null;
        }

        if ($this->mapScheduleStateCalculator->isOpen($mapConfig->timeRangeContainer, $reopensAt)) {
            return new MapScheduleChange($reopensAt, ScheduleChangeDirection::Opening);
        }

        $openingItem = $this->geolocatedObjectsCache->getItem($this->buildOpeningAfterManualClosureCacheKey($mapConfig, $reopensAt));
        if ($openingItem->isHit()) {
            return $openingItem->get()['opening'];
        }

        $opening = $this->mapScheduleStateCalculator->calculateNextChange($mapConfig->timeRangeContainer, $reopensAt);
        $this->geolocatedObjectsCache->save($openingItem->set(['opening' => $opening])->expiresAt($reopensAt));

        return $opening;
    }

    /**
     * The search walks up to a year of days, so its result is shared by every refresh until it may change.
     */
    private function findNextOpening(MapConfigInterface $mapConfig, DateTimeImmutable $now): ?MapScheduleChange
    {
        $nextOpeningItem = $this->geolocatedObjectsCache->getItem($this->buildNextOpeningCacheKey($mapConfig, $now));
        $earlierSearch = $nextOpeningItem->isHit() ? $nextOpeningItem->get() : null;
        if (is_array($earlierSearch) && $earlierSearch['searchedAt'] <= $now && $now < $earlierSearch['validUntil']) {
            return $earlierSearch['nextOpening'];
        }

        $nextOpening = $this->mapScheduleStateCalculator->calculateNextChange($mapConfig->timeRangeContainer, $now);
        // The map stays closed until the opening found; without one, the year searched moves on with time.
        $validUntil = $nextOpening->changeAt ?? $now->modify(sprintf('+%d seconds', self::NEXT_OPENING_SEARCH_RETRY_IN_SECONDS));
        $this->geolocatedObjectsCache->save(
            $nextOpeningItem
                ->set(['searchedAt' => $now, 'validUntil' => $validUntil, 'nextOpening' => $nextOpening])
                ->expiresAt($validUntil)
        );

        return $nextOpening;
    }

    private function buildNextOpeningCacheKey(MapConfigInterface $mapConfig, DateTimeImmutable $now): string
    {
        $timeRulesFingerprint = hash('xxh128', serialize([
            $mapConfig->mapName,
            $now->getTimezone()->getName(),
            $mapConfig->timeRangeContainer->getTimeRanges(),
        ]));

        return self::NEXT_OPENING_CACHE_KEY_PREFIX . $timeRulesFingerprint;
    }

    private function buildOpeningAfterManualClosureCacheKey(MapConfigInterface $mapConfig, DateTimeImmutable $reopensAt): string
    {
        $timeRulesFingerprint = hash('xxh128', serialize([
            $mapConfig->mapName,
            $reopensAt->getTimezone()->getName(),
            $mapConfig->timeRangeContainer->getTimeRanges(),
            $reopensAt->getTimestamp(),
        ]));

        return self::OPENING_AFTER_MANUAL_CLOSURE_CACHE_KEY_PREFIX . $timeRulesFingerprint;
    }

    /**
     * @return array<int, ?Coordinates> the coordinates of each object, keyed by its index in the map configuration
     */
    private function findCoordinatesOfEveryObject(MapConfigInterface $mapConfig, DateTimeImmutable $definitionReadAt): array
    {
        $coordinatesByObjectIndex = [];
        $unreadResponsesByObjectIndex = [];

        try {
            // Every request is started before any answer is read, so the sources answer at the same time.
            foreach ($mapConfig->geolocatableObjects as $objectIndex => $geolocatableObject) {
                $coordinatesWithoutTheSource = $this->findCoordinatesWithoutCallingTheSource($geolocatableObject, $mapConfig, $definitionReadAt);
                if (null !== $coordinatesWithoutTheSource) {
                    $coordinatesByObjectIndex[$objectIndex] = $coordinatesWithoutTheSource;

                    continue;
                }

                try {
                    $unreadResponsesByObjectIndex[$objectIndex] = $geolocatableObject->requestGeolocationSource();
                } catch (Throwable $exception) {
                    $coordinatesByObjectIndex[$objectIndex] = $this->handleSourceFailure($exception, $geolocatableObject, $mapConfig, $definitionReadAt);
                }
            }

            foreach ($unreadResponsesByObjectIndex as $objectIndex => $pendingResponse) {
                unset($unreadResponsesByObjectIndex[$objectIndex]);
                $geolocatableObject = $mapConfig->geolocatableObjects[$objectIndex];

                try {
                    $fetchedCoordinates = $geolocatableObject->extractCoordinates($pendingResponse);
                } catch (Throwable $exception) {
                    $coordinatesByObjectIndex[$objectIndex] = $this->handleSourceFailure($exception, $geolocatableObject, $mapConfig, $definitionReadAt);

                    continue;
                }

                $this->saveFetchedPosition($fetchedCoordinates, $geolocatableObject, $mapConfig);
                $this->geolocationSourceStatusStore->recordReceivedPosition($mapConfig->mapName, $geolocatableObject->name, $fetchedCoordinates, $definitionReadAt);
                $coordinatesByObjectIndex[$objectIndex] = $fetchedCoordinates;
            }
        } finally {
            // An unread response with an error status throws from its destructor, in place of the exception on its way out.
            foreach ($unreadResponsesByObjectIndex as $unreadResponse) {
                $unreadResponse->cancel();
            }
        }

        return $coordinatesByObjectIndex;
    }

    /**
     * @return ?Coordinates null when the source has to be called
     */
    private function findCoordinatesWithoutCallingTheSource(GeolocatableObjectInterface $geolocatableObject, MapConfigInterface $mapConfig, DateTimeImmutable $definitionReadAt): ?Coordinates
    {
        $positionCacheKey = self::POSITION_CACHE_KEY_PREFIX . $geolocatableObject->definitionFingerprint;
        $refreshIntervalInSeconds = $this->refreshIntervalInWholeSeconds($mapConfig->refreshInterval);

        if ($geolocatableObject->sandbox) {
            // if the object is sandboxed, we mock the coordinates base either on the default coordinates or on the previously cached coordinates
            $baseMockCoordinates = $mapConfig->defaultCoordinates;

            // check if the object is already cached
            $cachedItem = $this->geolocatedObjectsCache->getItem($positionCacheKey);
            if ($cachedItem->isHit()) {
                // if cached, use the cached coordinates as base for mocking
                $baseMockCoordinates = $cachedItem->get();
            }

            $coordinates = $geolocatableObject->mockCoordinates($baseMockCoordinates);
            $cachedItem->set($coordinates);
            $cachedItem->expiresAfter(3600); // cache for 1 hour for sandboxed objects
            $this->geolocatedObjectsCache->save($cachedItem);
            $this->geolocationSourceStatusStore->recordReceivedPosition($mapConfig->mapName, $geolocatableObject->name, $coordinates, $definitionReadAt);

            return $coordinates;
        }

        // A fresh cached position spares the API: the cache is shared across all instances.
        $positionItem = $this->geolocatedObjectsCache->getItem($positionCacheKey);
        if ($positionItem->isHit() && $this->ageInSeconds($positionItem->get()) < $refreshIntervalInSeconds) {
            return $positionItem->get();
        }

        return null;
    }

    private function saveFetchedPosition(Coordinates $coordinates, GeolocatableObjectInterface $geolocatableObject, MapConfigInterface $mapConfig): void
    {
        $positionItem = $this->geolocatedObjectsCache->getItem(self::POSITION_CACHE_KEY_PREFIX . $geolocatableObject->definitionFingerprint);
        $this->geolocatedObjectsCache->save(
            $positionItem
                ->set($coordinates)
                ->expiresAfter($this->refreshIntervalInWholeSeconds($mapConfig->refreshInterval))
        );

        // Kept for the longest allowed max age, whatever the current one: the max age of the map may be raised later,
        // and findLastKnownPosition() decides by the date of the position.
        $lastKnownItem = $this->geolocatedObjectsCache->getItem(self::LAST_KNOWN_CACHE_KEY_PREFIX . $geolocatableObject->definitionFingerprint);
        $this->geolocatedObjectsCache->save(
            $lastKnownItem
                ->set($coordinates)
                ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
        );
    }

    private function handleSourceFailure(Throwable $exception, GeolocatableObjectInterface $geolocatableObject, MapConfigInterface $mapConfig, DateTimeImmutable $definitionReadAt): ?Coordinates
    {
        $httpStatusCode = $exception instanceof HttpExceptionInterface ? $exception->getResponse()->getStatusCode() : null;

        if ($exception instanceof HttpClientExceptionInterface) {
            $this->logFetchFailure($exception, $httpStatusCode, $geolocatableObject, $mapConfig);
        } elseif ($exception instanceof InvalidCoordinatePathException || $exception instanceof InvalidCoordinateException) {
            $this->logger->critical($exception->getMessage());
        } else {
            $this->logger->critical(sprintf(
                'Unexpected error fetching geolocation data of object "%s" on map "%s": %s',
                $geolocatableObject->name,
                $mapConfig->mapName,
                ThrowableLogDescriber::describe($exception),
            ), [
                'url' => GeolocationSourceUrlRedactor::redactConfiguredUrl($geolocatableObject->url),
                'method' => $geolocatableObject->method,
            ]);
        }

        $this->geolocationSourceStatusStore->recordFailure(
            $mapConfig->mapName,
            $geolocatableObject->name,
            $this->now(),
            GeolocationSourceFailure::fromThrowable($exception),
            $httpStatusCode,
            $definitionReadAt,
        );

        return $this->findLastKnownPosition($geolocatableObject, $mapConfig);
    }

    private function findLastKnownPosition(GeolocatableObjectInterface $geolocatableObject, MapConfigInterface $mapConfig): ?Coordinates
    {
        $lastKnownItem = $this->geolocatedObjectsCache->getItem(self::LAST_KNOWN_CACHE_KEY_PREFIX . $geolocatableObject->definitionFingerprint);
        if (!$lastKnownItem->isHit()) {
            return null;
        }

        $lastKnownCoordinates = $lastKnownItem->get();
        if ($this->ageInSeconds($lastKnownCoordinates) < $mapConfig->lastKnownPositionMaxAge) {
            return $lastKnownCoordinates;
        }

        return null;
    }

    private function ageInSeconds(Coordinates $coordinates): float
    {
        if (null === $coordinates->dateTime) {
            return INF;
        }

        return (float) $this->now()->format('U.u') - (float) $coordinates->dateTime->format('U.u');
    }

    private function refreshIntervalInWholeSeconds(int $refreshIntervalInMilliseconds): int
    {
        return max(1, (int) ceil($refreshIntervalInMilliseconds / RefreshIntervalRequirements::MILLISECONDS_PER_SECOND));
    }

    private function logFetchFailure(
        HttpClientExceptionInterface $exception,
        ?int $httpStatusCode,
        GeolocatableObjectInterface $geolocatableObject,
        MapConfigInterface $mapConfig,
    ): void {
        $logContext = [
            'url' => GeolocationSourceUrlRedactor::redactConfiguredUrl($geolocatableObject->url),
            'method' => $geolocatableObject->method,
            'exceptionClass' => $exception::class,
        ];

        if (null !== $httpStatusCode) {
            // HttpClient builds the message from the error body, which may echo the API key back.
            $failure = sprintf('HTTP status %d', $httpStatusCode);
        } else {
            $failure = new \ReflectionClass($exception)->getShortName();
            $logContext['reason'] = GeolocationSourceUrlRedactor::redactRequestedUrls($exception->getMessage());
        }

        $this->logger->critical(
            sprintf('Error fetching geolocation data of object "%s" on map "%s": %s', $geolocatableObject->name, $mapConfig->mapName, $failure),
            $logContext,
        );
    }
}
