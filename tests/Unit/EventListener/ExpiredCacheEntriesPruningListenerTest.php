<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\ExpiredCacheEntriesPruningListener;
use Psr\Cache\CacheItemInterface;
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
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(1);

        $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool)->pruneExpiredEntriesWhenDue();

        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testPoolsAreNotPrunedAgainBeforeTheIntervalHasElapsed(): void
    {
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(1);
        $listener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $listener->pruneExpiredEntriesWhenDue();
        $this->clock->sleep(899);
        $listener->pruneExpiredEntriesWhenDue();
    }

    public function testPoolsArePrunedAgainOnceTheIntervalHasElapsed(): void
    {
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(2);
        $listener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $listener->pruneExpiredEntriesWhenDue();
        $this->clock->sleep(900);
        $listener->pruneExpiredEntriesWhenDue();
    }

    public function testAWorkerDoesNotReadTheSharedCacheAgainWithinTheInterval(): void
    {
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(1);
        $countingApplicationCachePool = new class ($this->sharedApplicationCachePool) implements CacheItemPoolInterface {
            public int $getItemCallCount = 0;

            public function __construct(private readonly CacheItemPoolInterface $innerCachePool)
            {
            }

            public function getItem(string $key): CacheItemInterface
            {
                ++$this->getItemCallCount;

                return $this->innerCachePool->getItem($key);
            }

            /**
             * @param list<string> $keys
             *
             * @return iterable<string, CacheItemInterface>
             */
            public function getItems(array $keys = []): iterable
            {
                return $this->innerCachePool->getItems($keys);
            }

            public function hasItem(string $key): bool
            {
                return $this->innerCachePool->hasItem($key);
            }

            public function clear(): bool
            {
                return $this->innerCachePool->clear();
            }

            public function deleteItem(string $key): bool
            {
                return $this->innerCachePool->deleteItem($key);
            }

            public function deleteItems(array $keys): bool
            {
                return $this->innerCachePool->deleteItems($keys);
            }

            public function save(CacheItemInterface $item): bool
            {
                return $this->innerCachePool->save($item);
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return $this->innerCachePool->saveDeferred($item);
            }

            public function commit(): bool
            {
                return $this->innerCachePool->commit();
            }
        };
        $listener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool, $countingApplicationCachePool);

        $listener->pruneExpiredEntriesWhenDue();
        $getItemCallCountAfterThePrune = $countingApplicationCachePool->getItemCallCount;
        $this->clock->sleep(450);
        $listener->pruneExpiredEntriesWhenDue();
        $listener->pruneExpiredEntriesWhenDue();

        $this->assertSame($getItemCallCountAfterThePrune, $countingApplicationCachePool->getItemCallCount);
    }

    public function testAFailingPoolIsLoggedWithItsClassOnlyAndDoesNotStopTheOtherPool(): void
    {
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(1, rateLimiterFailure: new RuntimeException('/var/cache/pools/secret-directory'));

        $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool)->pruneExpiredEntriesWhenDue();

        $this->assertSame(
            [[LogLevel::ERROR, 'Cache: pruning the expired entries of a pool failed (RuntimeException)', []]],
            $this->logger->cleanLogs(),
        );
    }

    public function testAFailingPruneIsNotRetriedBeforeTheNextInterval(): void
    {
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(1, rateLimiterFailure: new RuntimeException());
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
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(1);
        $firstWorkerListener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);
        $secondWorkerListener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool);

        $firstWorkerListener->pruneExpiredEntriesWhenDue();
        $secondWorkerListener->pruneExpiredEntriesWhenDue();
    }

    public function testASecondWorkerPrunesOnlyOnceTheIntervalHasElapsedSinceTheFirstOnePruned(): void
    {
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(2);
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
        $poolsNeverPrunedWhileLocked = $this->createPoolsExpectingPrunes(0);
        $poolsPrunedOnceUnlocked = $this->createPoolsExpectingPrunes(1);
        $lockOfAnotherWorker = $this->sharedPruneLockFactory->createLock('expired_cache_entries_pruning');
        $this->assertTrue($lockOfAnotherWorker->acquire());

        $this->createListener(...$poolsNeverPrunedWhileLocked)->pruneExpiredEntriesWhenDue();
        $lockOfAnotherWorker->release();
        $this->createListener(...$poolsPrunedOnceUnlocked)->pruneExpiredEntriesWhenDue();

        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testAFailingApplicationCacheIsLoggedWithItsClassOnlyAndPrunesNothing(): void
    {
        [$rateLimiterCachePool, $geolocatedObjectsCachePool] = $this->createPoolsExpectingPrunes(0);
        $failingApplicationCachePool = $this->createStub(CacheItemPoolInterface::class);
        $failingApplicationCachePool->method('getItem')->willThrowException(new RuntimeException('/var/cache/pools/secret-directory'));
        $listener = $this->createListener($rateLimiterCachePool, $geolocatedObjectsCachePool, $failingApplicationCachePool);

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

    /**
     * @return array{MockObject&CacheItemPoolInterface&PruneableInterface, MockObject&CacheItemPoolInterface&PruneableInterface}
     */
    private function createPoolsExpectingPrunes(int $expectedPruneCount, ?RuntimeException $rateLimiterFailure = null): array
    {
        $rateLimiterCachePool = $this->createPruneableCachePool();
        $rateLimiterPruneExpectation = $rateLimiterCachePool->expects($this->exactly($expectedPruneCount))->method('prune');
        if (null !== $rateLimiterFailure) {
            $rateLimiterPruneExpectation->willThrowException($rateLimiterFailure);
        }
        $geolocatedObjectsCachePool = $this->createPruneableCachePool();
        $geolocatedObjectsCachePool->expects($this->exactly($expectedPruneCount))->method('prune');

        return [$rateLimiterCachePool, $geolocatedObjectsCachePool];
    }

    private function createListener(
        CacheItemPoolInterface $rateLimiterCachePool,
        CacheItemPoolInterface $geolocatedObjectsCachePool,
        ?CacheItemPoolInterface $applicationCachePool = null,
    ): ExpiredCacheEntriesPruningListener {
        return new ExpiredCacheEntriesPruningListener(
            $rateLimiterCachePool,
            $geolocatedObjectsCachePool,
            $applicationCachePool ?? $this->sharedApplicationCachePool,
            $this->sharedPruneLockFactory,
            $this->clock,
            $this->logger,
        );
    }
}
