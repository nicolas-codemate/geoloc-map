<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\ExpiredCacheEntriesPruningListener;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class ExpiredCacheEntriesPruningListenerTest extends TestCase
{
    private MockClock $clock;

    private BufferingLogger $logger;

    /**
     * Stands for the application cache that all the workers of a container share.
     */
    private ArrayAdapter $sharedApplicationCachePool;

    private LockFactory $sharedPruneLockFactory;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-07 10:00:00');
        $this->logger = new BufferingLogger();
        $this->sharedApplicationCachePool = new ArrayAdapter();
        $this->sharedPruneLockFactory = new LockFactory(new InMemoryStore());
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
    }

    public function testBothPoolsArePrunedOnTheFirstCall(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->once())->method('prune');
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->once())->method('prune');

        $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool)->pruneExpiredEntriesWhenDue();

        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testPoolsAreNotPrunedAgainBeforeTheIntervalHasElapsed(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->once())->method('prune');
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->once())->method('prune');
        $listener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $listener->pruneExpiredEntriesWhenDue();
        $this->clock->sleep(899);
        $listener->pruneExpiredEntriesWhenDue();
    }

    public function testPoolsArePrunedAgainOnceTheIntervalHasElapsed(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->exactly(2))->method('prune');
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->exactly(2))->method('prune');
        $listener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $listener->pruneExpiredEntriesWhenDue();
        $this->clock->sleep(900);
        $listener->pruneExpiredEntriesWhenDue();
    }

    public function testAFailingPoolIsLoggedWithItsClassOnlyAndDoesNotStopTheOtherPool(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->once())->method('prune')->willThrowException(new RuntimeException('/var/cache/pools/secret-directory'));
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->once())->method('prune');

        $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool)->pruneExpiredEntriesWhenDue();

        $this->assertSame(
            [[LogLevel::ERROR, 'Cache: pruning the expired entries of a pool failed (RuntimeException)', []]],
            $this->logger->cleanLogs(),
        );
    }

    public function testAFailingPruneIsNotRetriedBeforeTheNextInterval(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->once())->method('prune')->willThrowException(new RuntimeException());
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->once())->method('prune');
        $listener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $listener->pruneExpiredEntriesWhenDue();
        $listener->pruneExpiredEntriesWhenDue();
    }

    public function testAPoolThatCannotBePrunedIsSkipped(): void
    {
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->once())->method('prune');

        $this->createListener($this->createStub(CacheItemPoolInterface::class), $geolocatedObjectsCachePool)->pruneExpiredEntriesWhenDue();

        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testASecondWorkerDoesNotPruneRightAfterTheFirstOne(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->once())->method('prune');
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->once())->method('prune');
        $firstWorkerListener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);
        $secondWorkerListener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $firstWorkerListener->pruneExpiredEntriesWhenDue();
        $secondWorkerListener->pruneExpiredEntriesWhenDue();
    }

    public function testASecondWorkerPrunesOnlyOnceTheIntervalHasElapsedSinceTheFirstOnePruned(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->exactly(2))->method('prune');
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->exactly(2))->method('prune');
        $firstWorkerListener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);
        $secondWorkerListener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $firstWorkerListener->pruneExpiredEntriesWhenDue();
        $this->clock->sleep(899);
        $secondWorkerListener->pruneExpiredEntriesWhenDue();
        $this->clock->sleep(1);
        $secondWorkerListener->pruneExpiredEntriesWhenDue();
        $firstWorkerListener->pruneExpiredEntriesWhenDue();
    }

    public function testAWorkerSkipsThePruneWhileAnotherWorkerHoldsTheLock(): void
    {
        $poolsNeverPrunedWhileLocked = [$this->createPruneableCachePool(), $this->createPruneableCachePool()];
        foreach ($poolsNeverPrunedWhileLocked as $poolNeverPrunedWhileLocked) {
            $poolNeverPrunedWhileLocked->expects($this->never())->method('prune');
        }
        $poolsPrunedOnceUnlocked = [$this->createPruneableCachePool(), $this->createPruneableCachePool()];
        foreach ($poolsPrunedOnceUnlocked as $poolPrunedOnceUnlocked) {
            $poolPrunedOnceUnlocked->expects($this->once())->method('prune');
        }
        $lockOfAnotherWorker = $this->sharedPruneLockFactory->createLock('expired_cache_entries_pruning');
        $this->assertTrue($lockOfAnotherWorker->acquire());

        $this->createListener(...$poolsNeverPrunedWhileLocked)->pruneExpiredEntriesWhenDue();
        $lockOfAnotherWorker->release();
        $this->createListener(...$poolsPrunedOnceUnlocked)->pruneExpiredEntriesWhenDue();

        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testAFailingApplicationCacheIsLoggedWithItsClassOnlyAndPrunesNothing(): void
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterCachePool->expects($this->never())->method('prune');
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->never())->method('prune');
        $failingApplicationCachePool = $this->createStub(CacheItemPoolInterface::class);
        $failingApplicationCachePool->method('getItem')->willThrowException(new RuntimeException('/var/cache/pools/secret-directory'));
        $listener = new ExpiredCacheEntriesPruningListener(
            $rateLimiterCachePool,
            $geolocatedObjectsCachePool,
            $failingApplicationCachePool,
            $this->sharedPruneLockFactory,
            $this->clock,
            $this->logger,
        );

        $listener->pruneExpiredEntriesWhenDue();

        $this->assertSame(
            [[LogLevel::ERROR, 'Cache: the expired entries could not be pruned (RuntimeException)', []]],
            $this->logger->cleanLogs(),
        );
    }

    private function createPruneableCachePool(): MockObject&CacheItemPoolInterface&PruneableInterface
    {
        /** @var MockObject&CacheItemPoolInterface&PruneableInterface $pruneableCachePool */
        $pruneableCachePool = $this->createMockForIntersectionOfInterfaces([CacheItemPoolInterface::class, PruneableInterface::class]);

        return $pruneableCachePool;
    }

    private function createListener(CacheItemPoolInterface $rateLimiterCachePool, CacheItemPoolInterface $geolocatedObjectsCachePool): ExpiredCacheEntriesPruningListener
    {
        return new ExpiredCacheEntriesPruningListener(
            $rateLimiterCachePool,
            $geolocatedObjectsCachePool,
            $this->sharedApplicationCachePool,
            $this->sharedPruneLockFactory,
            $this->clock,
            $this->logger,
        );
    }
}
