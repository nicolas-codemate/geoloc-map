<?php

declare(strict_types=1);


namespace App\Twig\Components;

use App\Enum\GeolocationSourceFailure;
use App\Enum\ScheduleChangeDirection;
use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\Exception\MapConfigNotFoundException;
use App\Model\Coordinates;
use App\Model\GeolocatedObjectInterface;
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

    #[LiveProp]
    public ?string $mapName = null;
    #[LiveProp]
    public ?int $height = null;
    #[LiveProp]
    public ?int $refreshInterval = null;
    #[LiveProp]
    public bool $hasMarkers = false;
    #[LiveProp]
    public bool $isLoading = true;
    #[LiveProp]
    public string $customMessage = MapConfig::DEFAULT_CUSTOM_MESSAGE;
    #[LiveProp]
    public bool $hasConfiguredCustomMessage = false;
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
        $this->showCustomMessage($mapConfig->customMessage);

        $map = new Map('default')
            ->center(
                new Point(
                    latitude: $mapConfig->defaultCoordinates->latitude,
                    longitude: $mapConfig->defaultCoordinates->longitude,
                )
            )
            ->zoom($mapConfig->defaultZoomLevel)
            ->fitBoundsToMarkers(false) // map_controller.js fits the view itself, to leave room for the popups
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

        $hasNoSourceToWaitFor = null !== $this->closingNotice || [] === $mapConfig->geolocatedObjects;
        if ($hasNoSourceToWaitFor) {
            $this->isLoading = false;
        }

        return $map;
    }

    #[LiveAction]
    public function refreshMap(): void
    {
        $map = $this->getMap();
        $this->showConfigurationOnMap($map);
        $this->hasMarkers = [] !== $map->toArray()['markers'];
        $this->isLoading = false;
    }

    private function showConfigurationOnMap(Map $map): void
    {
        assert($this->mapName !== null, 'mapName must be set');

        try {
            $mapConfig = $this->mapConfigBuilder->buildMapConfig($this->mapName);
        } catch (MapConfigNotFoundException) {
            $this->logger->info(sprintf('Map config "%s" not found on refresh, showing no data.', $this->mapName));
            $map->removeAllMarkers();
            $this->showCustomMessage(null);
            $this->closingNotice = null;

            return;
        }

        $this->showCustomMessage($mapConfig->customMessage);
        $now = $this->now();
        $this->closingNotice = $this->buildClosingNotice($mapConfig, $now);
        $this->removeMarkersOfUnconfiguredObjects($map, $mapConfig);
        $this->fetchGeolocationData($map, $mapConfig);
    }

    private function removeMarkersOfUnconfiguredObjects(Map $map, MapConfigInterface $mapConfig): void
    {
        $configuredObjectNames = array_map(
            static fn(GeolocatedObjectInterface $geolocatedObject): string => $geolocatedObject->name,
            $mapConfig->geolocatedObjects,
        );

        foreach ($map->toArray()['markers'] as $marker) {
            if (!in_array($marker['id'], $configuredObjectNames, true)) {
                $map->removeMarker($marker['id']);
            }
        }
    }

    private function fetchGeolocationData(Map $map, MapConfigInterface $mapConfig): void
    {
        if (null !== $this->closingNotice) {
            $map->removeAllMarkers();
            $this->logger->info(sprintf('Outside its time rules: %s', $mapConfig->timeRuleContainer));

            return;
        }

        $coordinatesByObjectIndex = $this->findCoordinatesOfEveryObject($mapConfig);

        foreach ($mapConfig->geolocatedObjects as $objectIndex => $geolocatedObject) {
            $coordinates = $coordinatesByObjectIndex[$objectIndex];
            if (null === $coordinates) {
                $map->removeMarker($geolocatedObject->name);

                continue;
            }

            $map
                ->removeMarker($geolocatedObject->name)
                ->addMarker(
                    new Marker(
                        position: new Point(
                            latitude: $coordinates->latitude,
                            longitude: $coordinates->longitude,
                        ),
                        title: $geolocatedObject->name,
                        infoWindow: new InfoWindow(
                            content: sprintf('<h4>%s</h4>', htmlspecialchars($geolocatedObject->name, ENT_QUOTES | ENT_SUBSTITUTE)),
                            opened: false, // manage opening in javascript
                        ),
                        id: $geolocatedObject->name
                    )
                );
        }
    }

    private function showCustomMessage(?string $configuredCustomMessage): void
    {
        $this->customMessage = $configuredCustomMessage ?? MapConfig::DEFAULT_CUSTOM_MESSAGE;
        $this->hasConfiguredCustomMessage = null !== $configuredCustomMessage && '' !== trim($configuredCustomMessage);
    }

    private function buildClosingNotice(MapConfigInterface $mapConfig, DateTimeImmutable $now): ?string
    {
        $manualClosure = $mapConfig->manualClosure;
        if (null !== $manualClosure && $manualClosure->isActiveAt($now)) {
            return $this->mapScheduleStateDescriber->describeClosedMap($this->findOpeningAfterManualClosure($mapConfig, $manualClosure), $now);
        }

        if ($this->mapScheduleStateCalculator->isOpen($mapConfig->timeRuleContainer, $now)) {
            return null;
        }

        return $this->mapScheduleStateDescriber->describeClosedMap($this->mapScheduleStateCalculator->calculateNextChange($mapConfig->mapName, $mapConfig->timeRuleContainer, $now), $now);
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

        if ($this->mapScheduleStateCalculator->isOpen($mapConfig->timeRuleContainer, $reopensAt)) {
            return new MapScheduleChange($reopensAt, ScheduleChangeDirection::Opening);
        }

        return $this->mapScheduleStateCalculator->calculateNextChange($mapConfig->mapName, $mapConfig->timeRuleContainer, $reopensAt);
    }

    /**
     * @return array<int, ?Coordinates> the coordinates of each object, keyed by its index in the map configuration
     */
    private function findCoordinatesOfEveryObject(MapConfigInterface $mapConfig): array
    {
        $coordinatesByObjectIndex = [];
        $unreadResponsesByObjectIndex = [];

        try {
            // Every request is started before any answer is read, so the sources answer at the same time.
            foreach ($mapConfig->geolocatedObjects as $objectIndex => $geolocatedObject) {
                $coordinatesWithoutTheSource = $this->findCoordinatesWithoutCallingTheSource($geolocatedObject, $mapConfig);
                if (null !== $coordinatesWithoutTheSource) {
                    $coordinatesByObjectIndex[$objectIndex] = $coordinatesWithoutTheSource;

                    continue;
                }

                try {
                    $unreadResponsesByObjectIndex[$objectIndex] = $geolocatedObject->requestGeolocationSource();
                } catch (Throwable $exception) {
                    $coordinatesByObjectIndex[$objectIndex] = $this->handleSourceFailure($exception, $geolocatedObject, $mapConfig);
                }
            }

            foreach ($unreadResponsesByObjectIndex as $objectIndex => $pendingResponse) {
                unset($unreadResponsesByObjectIndex[$objectIndex]);
                $geolocatedObject = $mapConfig->geolocatedObjects[$objectIndex];

                try {
                    $fetchedCoordinates = $geolocatedObject->extractCoordinates($pendingResponse);
                } catch (Throwable $exception) {
                    $coordinatesByObjectIndex[$objectIndex] = $this->handleSourceFailure($exception, $geolocatedObject, $mapConfig);

                    continue;
                }

                $this->saveFetchedPosition($fetchedCoordinates, $geolocatedObject, $mapConfig);
                $this->geolocationSourceStatusStore->recordReceivedPosition($geolocatedObject->sourceStatusKey, $fetchedCoordinates);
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
    private function findCoordinatesWithoutCallingTheSource(GeolocatedObjectInterface $geolocatedObject, MapConfigInterface $mapConfig): ?Coordinates
    {
        $positionCacheKey = self::POSITION_CACHE_KEY_PREFIX . $geolocatedObject->definitionFingerprint;
        $refreshIntervalInSeconds = $this->refreshIntervalInWholeSeconds($mapConfig->refreshInterval);

        if ($geolocatedObject->sandbox) {
            // if the object is sandboxed, we mock the coordinates base either on the default coordinates or on the previously cached coordinates
            $baseMockCoordinates = $mapConfig->defaultCoordinates;

            // check if the object is already cached
            $cachedItem = $this->geolocatedObjectsCache->getItem($positionCacheKey);
            if ($cachedItem->isHit()) {
                // if cached, use the cached coordinates as base for mocking
                $baseMockCoordinates = $cachedItem->get();
            }

            $coordinates = $geolocatedObject->mockCoordinates($baseMockCoordinates);
            $cachedItem->set($coordinates);
            $cachedItem->expiresAfter(3600); // cache for 1 hour for sandboxed objects
            $this->geolocatedObjectsCache->save($cachedItem);
            $this->geolocationSourceStatusStore->recordReceivedPosition($geolocatedObject->sourceStatusKey, $coordinates);

            return $coordinates;
        }

        // A fresh cached position spares the API: the cache is shared across all instances.
        $positionItem = $this->geolocatedObjectsCache->getItem($positionCacheKey);
        if ($positionItem->isHit() && $this->ageInSeconds($positionItem->get()) < $refreshIntervalInSeconds) {
            return $positionItem->get();
        }

        return null;
    }

    private function saveFetchedPosition(Coordinates $coordinates, GeolocatedObjectInterface $geolocatedObject, MapConfigInterface $mapConfig): void
    {
        $positionItem = $this->geolocatedObjectsCache->getItem(self::POSITION_CACHE_KEY_PREFIX . $geolocatedObject->definitionFingerprint);
        $this->geolocatedObjectsCache->save(
            $positionItem
                ->set($coordinates)
                ->expiresAfter($this->refreshIntervalInWholeSeconds($mapConfig->refreshInterval))
        );

        // Kept for the longest allowed max age, whatever the current one: the max age of the map may be raised later,
        // and findLastKnownPosition() decides by the date of the position.
        $lastKnownItem = $this->geolocatedObjectsCache->getItem(self::LAST_KNOWN_CACHE_KEY_PREFIX . $geolocatedObject->definitionFingerprint);
        $this->geolocatedObjectsCache->save(
            $lastKnownItem
                ->set($coordinates)
                ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
        );
    }

    private function handleSourceFailure(Throwable $exception, GeolocatedObjectInterface $geolocatedObject, MapConfigInterface $mapConfig): ?Coordinates
    {
        $httpStatusCode = $exception instanceof HttpExceptionInterface ? $exception->getResponse()->getStatusCode() : null;

        if ($exception instanceof HttpClientExceptionInterface) {
            $this->logFetchFailure($exception, $httpStatusCode, $geolocatedObject, $mapConfig);
        } elseif ($exception instanceof InvalidCoordinatePathException || $exception instanceof InvalidCoordinateException) {
            $this->logger->critical(sprintf(
                'Unreadable position of object "%s" on map "%s": %s',
                $geolocatedObject->name,
                $mapConfig->mapName,
                $exception->getMessage(),
            ), [
                'url' => GeolocationSourceUrlRedactor::redactConfiguredUrl($geolocatedObject->url),
                'method' => $geolocatedObject->method,
            ]);
        } else {
            $this->logger->critical(sprintf(
                'Unexpected error fetching geolocation data of object "%s" on map "%s": %s',
                $geolocatedObject->name,
                $mapConfig->mapName,
                ThrowableLogDescriber::describe($exception),
            ), [
                'url' => GeolocationSourceUrlRedactor::redactConfiguredUrl($geolocatedObject->url),
                'method' => $geolocatedObject->method,
            ]);
        }

        $this->geolocationSourceStatusStore->recordFailure(
            $geolocatedObject->sourceStatusKey,
            $this->now(),
            GeolocationSourceFailure::fromThrowable($exception),
            $httpStatusCode,
        );

        return $this->findLastKnownPosition($geolocatedObject, $mapConfig);
    }

    private function findLastKnownPosition(GeolocatedObjectInterface $geolocatedObject, MapConfigInterface $mapConfig): ?Coordinates
    {
        $lastKnownItem = $this->geolocatedObjectsCache->getItem(self::LAST_KNOWN_CACHE_KEY_PREFIX . $geolocatedObject->definitionFingerprint);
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
        GeolocatedObjectInterface $geolocatedObject,
        MapConfigInterface $mapConfig,
    ): void {
        $logContext = [
            'url' => GeolocationSourceUrlRedactor::redactConfiguredUrl($geolocatedObject->url),
            'method' => $geolocatedObject->method,
            'exceptionClass' => $exception::class,
        ];

        if (null !== $httpStatusCode) {
            // HttpClient builds the message from the error body, which may echo the API key back.
            $failure = sprintf('HTTP status %d', $httpStatusCode);
        } else {
            $failure = ThrowableLogDescriber::describe($exception);
        }

        $this->logger->critical(
            sprintf('Error fetching geolocation data of object "%s" on map "%s": %s', $geolocatedObject->name, $mapConfig->mapName, $failure),
            $logContext,
        );
    }
}
