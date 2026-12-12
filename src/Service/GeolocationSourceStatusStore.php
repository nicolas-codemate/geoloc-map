<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceFailure;
use App\Model\Coordinates;
use App\Model\GeolocationSourceStatus;
use App\Model\StoredGeolocationSourceStatus;
use App\Security\ThrowableLogDescriber;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use Closure;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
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
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param DateTimeImmutable $definitionReadAt when the public page read the object before calling its source: a status cleared after it is kept cleared, since the answer may come from a former source
     */
    public function recordReceivedPosition(string $mapName, string $objectName, Coordinates $receivedPosition, DateTimeImmutable $definitionReadAt): void
    {
        $this->recordStatus(
            $mapName,
            $objectName,
            $definitionReadAt,
            static fn(GeolocationSourceStatus $status): GeolocationSourceStatus => $status->withReceivedPosition($receivedPosition),
        );
    }

    /**
     * @param DateTimeImmutable $definitionReadAt when the public page read the object before calling its source: a status cleared after it is kept cleared, since the answer may come from a former source
     */
    public function recordFailure(string $mapName, string $objectName, DateTimeImmutable $failedAt, GeolocationSourceFailure $failure, ?int $httpStatusCode, DateTimeImmutable $definitionReadAt): void
    {
        $this->recordStatus(
            $mapName,
            $objectName,
            $definitionReadAt,
            static fn(GeolocationSourceStatus $status): GeolocationSourceStatus => $status->withFailure($failedAt, $failure, $httpStatusCode),
        );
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
                    $statusesByObjectName[$objectNamesByCacheKey[$cacheKey]] = $this->readStoredStatus($statusItem->get())?->status;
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
        $this->forgetEach($mapName, [$objectName]);
    }

    /**
     * Keeps the date of the clearing instead of deleting the entry, so the answer of a refresh already in flight is not recorded.
     *
     * @param list<string> $objectNames
     */
    public function forgetEach(string $mapName, array $objectNames): void
    {
        if ([] === $objectNames) {
            return;
        }

        try {
            $clearedStatus = new StoredGeolocationSourceStatus(null, $this->clock->now());
            $cacheKeys = array_map(fn(string $objectName): string => $this->buildCacheKey($mapName, $objectName), $objectNames);

            foreach ($this->geolocatedObjectsCache->getItems($cacheKeys) as $statusItem) {
                $this->geolocatedObjectsCache->saveDeferred(
                    $statusItem
                        ->set($clearedStatus)
                        ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
                );
            }
            $this->geolocatedObjectsCache->commit();
        } catch (Throwable $exception) {
            $this->logger->warning(sprintf(
                'Cannot forget the geolocation source statuses of %d object(s) on map "%s": %s',
                count($objectNames),
                $mapName,
                ThrowableLogDescriber::describe($exception),
            ));
        }
    }

    /**
     * @param Closure(GeolocationSourceStatus): GeolocationSourceStatus $updateStatus
     */
    private function recordStatus(string $mapName, string $objectName, DateTimeImmutable $definitionReadAt, Closure $updateStatus): void
    {
        try {
            $statusItem = $this->geolocatedObjectsCache->getItem($this->buildCacheKey($mapName, $objectName));
            $storedStatus = $this->readStoredStatus($statusItem->isHit() ? $statusItem->get() : null);
            if (null !== $storedStatus && $storedStatus->isClearedAfter($definitionReadAt)) {
                return;
            }

            $currentStatus = $storedStatus->status ?? GeolocationSourceStatus::noPositionReceived();
            $this->geolocatedObjectsCache->save(
                $statusItem
                    ->set(new StoredGeolocationSourceStatus($updateStatus($currentStatus), $storedStatus?->clearedAt))
                    ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
            );
        } catch (Throwable $exception) {
            $this->logRecordingFailure($exception, $mapName, $objectName);
        }
    }

    private function readStoredStatus(mixed $storedValue): ?StoredGeolocationSourceStatus
    {
        return $storedValue instanceof StoredGeolocationSourceStatus ? $storedValue : null;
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
