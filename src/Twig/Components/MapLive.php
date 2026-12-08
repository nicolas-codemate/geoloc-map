<?php

declare(strict_types=1);


namespace App\Twig\Components;

use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\Exception\MapConfigNotFoundException;
use App\Model\Coordinates;
use App\Model\GeolocatableObjectInterface;
use App\Model\MapConfig;
use App\Model\MapConfigInterface;
use App\Security\GeolocationSourceUrlRedactor;
use App\Security\ThrowableLogDescriber;
use App\Service\MapConfigBuilder;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\RefreshIntervalRequirements;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockAwareTrait;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\Map\Bridge\Leaflet\LeafletOptions;
use Symfony\UX\Map\Bridge\Leaflet\Option\TileLayer;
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
    public bool $hasMarkers = true;
    #[LiveProp]
    public bool $isLoading = true;
    #[LiveProp]
    public string $customMessage = MapConfig::DEFAULT_CUSTOM_MESSAGE;

    public function __construct(
        private readonly MapConfigBuilder $mapConfigBuilder,
        private readonly LoggerInterface $logger,
        #[Target('geolocated_objects')]
        private readonly CacheItemPoolInterface $geolocatedObjectsCache,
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
                    ->tileLayer(
                        new TileLayer(
                            url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                            attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
                            options: ['maxZoom' => 19]
                        )
                    )
            );

        $this->fetchGeolocationData($map, $mapConfig);

        $this->isLoading = false;

        return $map;
    }

    #[LiveAction]
    public function refreshMap(): void
    {
        assert($this->mapName !== null, 'mapName must be set');
        $map = $this->getMap();

        try {
            $mapConfig = $this->mapConfigBuilder->buildMapConfig($this->mapName);
        } catch (MapConfigNotFoundException) {
            $this->logger->info(sprintf('Map config "%s" not found on refresh, showing no data.', $this->mapName));
            $map->removeAllMarkers();
            $this->hasMarkers = false;
            $this->customMessage = MapConfig::DEFAULT_CUSTOM_MESSAGE;

            return;
        }

        $this->customMessage = $mapConfig->customMessage;
        $this->removeMarkersOfUnconfiguredObjects($map, $mapConfig);
        $this->fetchGeolocationData($map, $mapConfig);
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

    private function fetchGeolocationData(Map $map, MapConfigInterface $mapConfig): void
    {
        $now = new DatePoint($this->now()->format(\DateTimeInterface::ATOM));
        if (false === $mapConfig->timeRangeContainer->matches($now)) {
            $this->hasMarkers = false;
            $this->logger->info(sprintf('Outside its time rules: %s', $mapConfig->timeRangeContainer));

            return;
        }

        $locatedObjectsCount = 0;
        foreach ($mapConfig->geolocatableObjects as $geolocatableObject) {
            $coordinates = $this->getObjectCoordinates($geolocatableObject, $mapConfig);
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

    private function getObjectCoordinates(GeolocatableObjectInterface $geolocatableObject, MapConfigInterface $mapConfig): ?Coordinates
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

            return $coordinates;
        }

        // A fresh cached position spares the API: the cache is shared across all instances.
        $positionItem = $this->geolocatedObjectsCache->getItem($positionCacheKey);
        if ($positionItem->isHit() && $this->ageInSeconds($positionItem->get()) < $refreshIntervalInSeconds) {
            return $positionItem->get();
        }

        try {
            $coordinates = $geolocatableObject->fetchGeolocationData();
        } catch (HttpClientExceptionInterface $exception) {
            $this->logFetchFailure($exception, $geolocatableObject, $mapConfig);

            return $this->findLastKnownPosition($geolocatableObject, $mapConfig);
        } catch (InvalidCoordinatePathException|InvalidCoordinateException $exception) {
            $this->logger->critical($exception->getMessage());

            return $this->findLastKnownPosition($geolocatableObject, $mapConfig);
        } catch (Throwable $exception) {
            $this->logger->critical(sprintf(
                'Unexpected error fetching geolocation data of object "%s" on map "%s": %s',
                $geolocatableObject->name,
                $mapConfig->mapName,
                ThrowableLogDescriber::describe($exception),
            ), [
                'url' => GeolocationSourceUrlRedactor::redactConfiguredUrl($geolocatableObject->url),
                'method' => $geolocatableObject->method,
            ]);

            return $this->findLastKnownPosition($geolocatableObject, $mapConfig);
        }

        $this->geolocatedObjectsCache->save(
            $positionItem
                ->set($coordinates)
                ->expiresAfter($refreshIntervalInSeconds)
        );

        // Kept for the longest allowed max age, whatever the current one: the max age of the map may be raised later,
        // and findLastKnownPosition() decides by the date of the position.
        $lastKnownItem = $this->geolocatedObjectsCache->getItem(self::LAST_KNOWN_CACHE_KEY_PREFIX . $geolocatableObject->definitionFingerprint);
        $this->geolocatedObjectsCache->save(
            $lastKnownItem
                ->set($coordinates)
                ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
        );

        return $coordinates;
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
        GeolocatableObjectInterface $geolocatableObject,
        MapConfigInterface $mapConfig,
    ): void {
        $logContext = [
            'url' => GeolocationSourceUrlRedactor::redactConfiguredUrl($geolocatableObject->url),
            'method' => $geolocatableObject->method,
            'exceptionClass' => $exception::class,
        ];

        if ($exception instanceof HttpExceptionInterface) {
            // HttpClient builds the message from the error body, which may echo the API key back.
            $failure = sprintf('HTTP status %d', $exception->getResponse()->getStatusCode());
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
