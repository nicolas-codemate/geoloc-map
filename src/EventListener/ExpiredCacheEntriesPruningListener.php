<?php

declare(strict_types=1);

namespace App\EventListener;

use Monolog\Attribute\WithMonologChannel;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * Deletes the expired entries of the filesystem cache pools once the response is sent, so that nothing depends on the scheduler service.
 */
#[WithMonologChannel('cache')]
final class ExpiredCacheEntriesPruningListener
{
    /**
     * Same length as the window of the administrator_login limiter: the pool then holds the entries of about two windows at most.
     */
    private const int PRUNE_INTERVAL_IN_SECONDS = 900;

    public const string NEXT_PRUNE_AT_CACHE_KEY = 'expired_cache_entries_pruning.next_prune_at';

    private const string PRUNE_LOCK_NAME = 'expired_cache_entries_pruning';

    /**
     * Copy of the shared date kept by this worker, so that a request within the interval reads no file.
     */
    private ?int $workerNextPruneAtTimestamp = null;

    public function __construct(
        #[Autowire(service: 'cache.rate_limiter')]
        private CacheItemPoolInterface $rateLimiterCachePool,
        #[Target('geolocated_objects')]
        private CacheItemPoolInterface $geolocatedObjectsCachePool,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $applicationCachePool,
        #[Target('cache_pruning')]
        private LockFactory $pruneLockFactory,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: an exception on kernel.terminate stops the FrankenPHP worker.
     * Runs at most once per interval for all the workers of the container, because a prune scans the whole pool directory:
     * the date of the next prune is shared through the application cache, and a worker that finds the lock taken goes on serving.
     */
    #[AsEventListener(KernelEvents::TERMINATE)]
    public function pruneExpiredEntriesWhenDue(): void
    {
        try {
            $this->pruneExpiredEntriesFromOneWorkerWhenDue();
        } catch (Throwable $exception) {
            $this->logger->error(sprintf('Cache: the expired entries could not be pruned (%s)', $exception::class));
        }
    }

    private function pruneExpiredEntriesFromOneWorkerWhenDue(): void
    {
        if (!$this->isPruneDue()) {
            return;
        }

        $pruneLock = $this->pruneLockFactory->createLock(self::PRUNE_LOCK_NAME);
        if (!$pruneLock->acquire()) {
            return;
        }

        try {
            // Another worker may have pruned between the first check and the lock.
            if (!$this->isPruneDue()) {
                return;
            }

            $this->recordNextPruneAt();
            $this->pruneExpiredEntries($this->rateLimiterCachePool);
            $this->pruneExpiredEntries($this->geolocatedObjectsCachePool);
        } finally {
            $pruneLock->release();
        }
    }

    /**
     * @phpstan-impure
     */
    private function isPruneDue(): bool
    {
        $currentTimestamp = $this->clock->now()->getTimestamp();
        if (null !== $this->workerNextPruneAtTimestamp && $currentTimestamp < $this->workerNextPruneAtTimestamp) {
            return false;
        }

        $nextPruneAtTimestamp = $this->applicationCachePool->getItem(self::NEXT_PRUNE_AT_CACHE_KEY)->get();
        if (!is_int($nextPruneAtTimestamp)) {
            return true;
        }

        $this->workerNextPruneAtTimestamp = $nextPruneAtTimestamp;

        return $nextPruneAtTimestamp <= $currentTimestamp;
    }

    private function recordNextPruneAt(): void
    {
        $nextPruneAtTimestamp = $this->clock->now()->getTimestamp() + self::PRUNE_INTERVAL_IN_SECONDS;
        $nextPruneAtItem = $this->applicationCachePool->getItem(self::NEXT_PRUNE_AT_CACHE_KEY);
        $nextPruneAtItem->set($nextPruneAtTimestamp);
        $this->applicationCachePool->save($nextPruneAtItem);
        $this->workerNextPruneAtTimestamp = $nextPruneAtTimestamp;
    }

    private function pruneExpiredEntries(CacheItemPoolInterface $cachePool): void
    {
        if (!$cachePool instanceof PruneableInterface) {
            return;
        }

        try {
            $cachePool->prune();
        } catch (Throwable $exception) {
            $this->logger->error(sprintf('Cache: pruning the expired entries of a pool failed (%s)', $exception::class));
        }
    }
}
