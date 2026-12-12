<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceFailure;
use App\Model\Coordinates;
use App\Model\GeolocationSourceStatus;
use App\Security\ThrowableLogDescriber;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Throwable;

/**
 * Keeps in the pool of the geolocated objects what the public page learned from each source: the last position received, or since when the source fails and why.
 * An entry is keyed by the names of the map and of the object, so the administration reads it without decrypting any object.
 * Nothing here throws: the public page must keep answering whatever the pool does.
 */
final readonly class GeolocationSourceStatusStore
{
    private const string CACHE_KEY_PREFIX = 'geoloc_source_status_';

    public function __construct(
        #[Target('geolocated_objects')]
        private CacheItemPoolInterface $geolocatedObjectsCache,
        private LoggerInterface $logger,
    ) {
    }

    public function recordReceivedPosition(string $mapName, string $objectName, Coordinates $receivedPosition): void
    {
        try {
            $statusItem = $this->geolocatedObjectsCache->getItem($this->buildCacheKey($mapName, $objectName));
            $status = $this->readStatus($statusItem->isHit() ? $statusItem->get() : null) ?? GeolocationSourceStatus::noPositionReceived();

            $this->geolocatedObjectsCache->save(
                $statusItem
                    ->set($status->withReceivedPosition($receivedPosition))
                    ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
            );
        } catch (Throwable $exception) {
            $this->logRecordingFailure($exception, $mapName, $objectName);
        }
    }

    public function recordFailure(string $mapName, string $objectName, DateTimeImmutable $failedAt, GeolocationSourceFailure $failure, ?int $httpStatusCode): void
    {
        try {
            $statusItem = $this->geolocatedObjectsCache->getItem($this->buildCacheKey($mapName, $objectName));
            $status = $this->readStatus($statusItem->isHit() ? $statusItem->get() : null) ?? GeolocationSourceStatus::noPositionReceived();

            $this->geolocatedObjectsCache->save(
                $statusItem
                    ->set($status->withFailure($failedAt, $failure, $httpStatusCode))
                    ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
            );
        } catch (Throwable $exception) {
            $this->logRecordingFailure($exception, $mapName, $objectName);
        }
    }

    public function find(string $mapName, string $objectName): ?GeolocationSourceStatus
    {
        return $this->findEach($mapName, [$objectName])[$objectName];
    }

    /**
     * @param list<string> $objectNames
     *
     * @return array<string, ?GeolocationSourceStatus> keyed by object name; null when the page never reached the source or the entry cannot be read
     */
    public function findEach(string $mapName, array $objectNames): array
    {
        $statusesByObjectName = array_fill_keys($objectNames, null);

        try {
            $objectNamesByCacheKey = [];
            foreach ($objectNames as $objectName) {
                $objectNamesByCacheKey[$this->buildCacheKey($mapName, $objectName)] = $objectName;
            }

            foreach ($this->geolocatedObjectsCache->getItems(array_keys($objectNamesByCacheKey)) as $cacheKey => $statusItem) {
                if ($statusItem->isHit()) {
                    $statusesByObjectName[$objectNamesByCacheKey[$cacheKey]] = $this->readStatus($statusItem->get());
                }
            }
        } catch (Throwable $exception) {
            $this->logger->warning(sprintf(
                'Cannot read the geolocation source statuses of map "%s": %s',
                $mapName,
                ThrowableLogDescriber::describe($exception),
            ));
        }

        return $statusesByObjectName;
    }

    public function forget(string $mapName, string $objectName): void
    {
        try {
            $this->geolocatedObjectsCache->deleteItem($this->buildCacheKey($mapName, $objectName));
        } catch (Throwable $exception) {
            $this->logger->warning(sprintf(
                'Cannot forget the geolocation source status of object "%s" on map "%s": %s',
                $objectName,
                $mapName,
                ThrowableLogDescriber::describe($exception),
            ));
        }
    }

    private function readStatus(mixed $storedValue): ?GeolocationSourceStatus
    {
        return $storedValue instanceof GeolocationSourceStatus ? $storedValue : null;
    }

    private function buildCacheKey(string $mapName, string $objectName): string
    {
        return self::CACHE_KEY_PREFIX . hash('xxh128', serialize([$mapName, $objectName]));
    }

    private function logRecordingFailure(Throwable $exception, string $mapName, string $objectName): void
    {
        $this->logger->warning(sprintf(
            'Cannot record the geolocation source status of object "%s" on map "%s": %s',
            $objectName,
            $mapName,
            ThrowableLogDescriber::describe($exception),
        ));
    }
}
