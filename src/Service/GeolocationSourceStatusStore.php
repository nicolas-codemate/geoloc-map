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
 * An entry is keyed by the source status key of the object, which changes with its source: a changed source starts with no state and nothing clears it by hand.
 * Nothing here throws: the public page must keep answering whatever the pool does.
 */
final readonly class GeolocationSourceStatusStore
{
    private const string CACHE_KEY_PREFIX = 'geoloc_source_state_';

    public function __construct(
        #[Target('geolocated_objects')]
        private CacheItemPoolInterface $geolocatedObjectsCache,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    public function recordReceivedPosition(string $sourceStatusKey, Coordinates $receivedPosition): void
    {
        $this->recordStatus(
            $sourceStatusKey,
            static fn(GeolocationSourceStatus $status): GeolocationSourceStatus => $status->withReceivedPosition($receivedPosition),
        );
    }

    public function recordFailure(string $sourceStatusKey, DateTimeImmutable $failedAt, GeolocationSourceFailure $failure, ?int $httpStatusCode): void
    {
        $this->recordStatus(
            $sourceStatusKey,
            static fn(GeolocationSourceStatus $status): GeolocationSourceStatus => $status->withFailure($failedAt, $failure, $httpStatusCode),
        );
    }

    public function find(string $sourceStatusKey): ?GeolocationSourceStatus
    {
        return $this->findEach([$sourceStatusKey])[$sourceStatusKey];
    }

    /**
     * @param list<string> $sourceStatusKeys
     *
     * @return array<string, ?GeolocationSourceStatus> keyed by source status key; null when the page never reached the source or the entry cannot be read
     */
    public function findEach(array $sourceStatusKeys): array
    {
        $statusesBySourceStatusKey = array_fill_keys($sourceStatusKeys, null);

        try {
            $sourceStatusKeysByCacheKey = [];
            foreach ($sourceStatusKeys as $sourceStatusKey) {
                $sourceStatusKeysByCacheKey[$this->buildCacheKey($sourceStatusKey)] = $sourceStatusKey;
            }

            foreach ($this->geolocatedObjectsCache->getItems(array_keys($sourceStatusKeysByCacheKey)) as $cacheKey => $statusItem) {
                if ($statusItem->isHit()) {
                    $statusesBySourceStatusKey[$sourceStatusKeysByCacheKey[$cacheKey]] = $this->readStoredStatus($statusItem->get())?->status;
                }
            }
        } catch (Throwable $exception) {
            $this->logger->warning(sprintf(
                'Cannot read %d geolocation source status(es): %s',
                count($sourceStatusKeys),
                ThrowableLogDescriber::describe($exception),
            ));
        }

        return $statusesBySourceStatusKey;
    }

    /**
     * @param Closure(GeolocationSourceStatus): GeolocationSourceStatus $updateStatus
     */
    private function recordStatus(string $sourceStatusKey, Closure $updateStatus): void
    {
        try {
            $statusItem = $this->geolocatedObjectsCache->getItem($this->buildCacheKey($sourceStatusKey));
            $storedStatus = $this->readStoredStatus($statusItem->isHit() ? $statusItem->get() : null);

            $now = $this->clock->now();
            $currentStatus = $storedStatus->status ?? GeolocationSourceStatus::noPositionReceived();
            $updatedStatus = $updateStatus($currentStatus);

            $isStoredStatusStillCurrent = null !== $storedStatus
                && $storedStatus->isRecordedLessThanARewriteIntervalBefore($now)
                && $storedStatus->status->showsTheSameStateAs($updatedStatus);
            if ($isStoredStatusStillCurrent) {
                return;
            }

            $this->geolocatedObjectsCache->save(
                $statusItem
                    ->set(new StoredGeolocationSourceStatus($updatedStatus, $now))
                    ->expiresAfter(LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS)
            );
        } catch (Throwable $exception) {
            $this->logger->warning(sprintf(
                'Cannot record a geolocation source status: %s',
                ThrowableLogDescriber::describe($exception),
            ));
        }
    }

    private function readStoredStatus(mixed $storedValue): ?StoredGeolocationSourceStatus
    {
        return $storedValue instanceof StoredGeolocationSourceStatus ? $storedValue : null;
    }

    private function buildCacheKey(string $sourceStatusKey): string
    {
        return self::CACHE_KEY_PREFIX . $sourceStatusKey;
    }
}
