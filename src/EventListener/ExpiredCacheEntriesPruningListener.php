<?php

declare(strict_types=1);

namespace App\EventListener;

use DateTimeImmutable;
use Monolog\Attribute\WithMonologChannel;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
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

    private ?DateTimeImmutable $nextPruneAt = null;

    public function __construct(
        #[Autowire(service: 'cache.rate_limiter')]
        private readonly CacheItemPoolInterface $rateLimiterCachePool,
        #[Target('geolocated_objects')]
        private readonly CacheItemPoolInterface $geolocatedObjectsCachePool,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: an exception on kernel.terminate stops the FrankenPHP worker.
     * Runs at most once per interval and per worker, because a prune scans the whole pool directory.
     */
    #[AsEventListener(KernelEvents::TERMINATE)]
    public function pruneExpiredEntriesWhenDue(): void
    {
        $now = $this->clock->now();
        if ($this->nextPruneAt !== null && $this->nextPruneAt > $now) {
            return;
        }

        $this->nextPruneAt = $now->modify(sprintf('+%d seconds', self::PRUNE_INTERVAL_IN_SECONDS));

        $this->pruneExpiredEntries($this->rateLimiterCachePool);
        $this->pruneExpiredEntries($this->geolocatedObjectsCachePool);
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
