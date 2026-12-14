<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\GeolocationSourceFailure;
use App\Model\Coordinates;
use App\Model\GeolocationSourceStatus;
use App\Service\GeolocationSourceStatusStore;
use App\Tests\Support\UtcDateTrait;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

class GeolocationSourceStatusStoreTest extends TestCase
{
    use UtcDateTrait;

    private const string SOURCE_STATUS_KEY = '0123456789abcdef0123456789abcdef';

    private ArrayAdapter $pool;
    private BufferingLogger $logger;
    private MockClock $clock;
    private GeolocationSourceStatusStore $store;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->logger = new BufferingLogger();
        $this->clock = new MockClock('2026-12-12 09:00:00');
        $this->store = new GeolocationSourceStatusStore($this->pool, $this->logger, $this->clock);
    }

    public function testSourceNeverReachedHasNoStatus(): void
    {
        $this->assertNull($this->store->find(self::SOURCE_STATUS_KEY));
    }

    public function testReceivedPositionIsFoundWithItsDate(): void
    {
        $receivedPosition = new Coordinates(48.1, 2.1, new DatePoint('2026-12-12 10:00:00'));

        $this->store->recordReceivedPosition(self::SOURCE_STATUS_KEY, $receivedPosition);

        $status = $this->store->find(self::SOURCE_STATUS_KEY);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertFalse($status->isFailing());
        $this->assertEquals($receivedPosition, $status->lastReceivedPosition);
        $this->assertEquals(new DatePoint('2026-12-12 10:00:00'), $status->lastReceivedPosition?->dateTime);
    }

    public function testFailureIsFoundWithItsCauseAndItsStartDateKeptByTheNextFailure(): void
    {
        $firstFailedAt = $this->createUtcDate('2026-12-12 10:00:00');
        $secondFailedAt = $this->createUtcDate('2026-12-12 10:12:00');

        $this->store->recordFailure(self::SOURCE_STATUS_KEY, $firstFailedAt, GeolocationSourceFailure::HttpStatus, 401);
        $this->store->recordFailure(self::SOURCE_STATUS_KEY, $secondFailedAt, GeolocationSourceFailure::HttpStatus, 401);

        $status = $this->store->find(self::SOURCE_STATUS_KEY);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertTrue($status->isFailing());
        $this->assertEquals($firstFailedAt, $status->failingSince);
        $this->assertSame(GeolocationSourceFailure::HttpStatus, $status->lastFailure);
        $this->assertSame(401, $status->lastFailureHttpStatusCode);
    }

    public function testReceivedPositionAfterFailuresClearsThemAndKeepsTheNewPosition(): void
    {
        $this->store->recordFailure(self::SOURCE_STATUS_KEY, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);
        $newPosition = new Coordinates(48.2, 2.2, new DatePoint('2026-12-12 10:05:00'));

        $this->store->recordReceivedPosition(self::SOURCE_STATUS_KEY, $newPosition);

        $status = $this->store->find(self::SOURCE_STATUS_KEY);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertFalse($status->isFailing());
        $this->assertEquals($newPosition, $status->lastReceivedPosition);
    }

    public function testFailureAfterAPositionKeepsThePosition(): void
    {
        $receivedPosition = new Coordinates(48.1, 2.1, new DatePoint('2026-12-12 10:00:00'));
        $this->store->recordReceivedPosition(self::SOURCE_STATUS_KEY, $receivedPosition);

        $this->store->recordFailure(self::SOURCE_STATUS_KEY, $this->createUtcDate('2026-12-12 10:05:00'), GeolocationSourceFailure::Unreachable, null);

        $status = $this->store->find(self::SOURCE_STATUS_KEY);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertTrue($status->isFailing());
        $this->assertEquals($receivedPosition, $status->lastReceivedPosition);
    }

    public function testStatusesAreSeparatedBySourceStatusKey(): void
    {
        $this->store->recordFailure(self::SOURCE_STATUS_KEY, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);

        $this->assertNull($this->store->find('other-source-status-key'));
    }

    public function testFindEachReturnsEveryKeyWithItsStatusOrNull(): void
    {
        $this->store->recordFailure('first-key', $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);

        $statusesBySourceStatusKey = $this->store->findEach(['first-key', 'second-key']);

        $this->assertSame(['first-key', 'second-key'], array_keys($statusesBySourceStatusKey));
        $this->assertInstanceOf(GeolocationSourceStatus::class, $statusesBySourceStatusKey['first-key']);
        $this->assertNull($statusesBySourceStatusKey['second-key']);
    }

    public function testFindEachWithoutKeyReturnsNothing(): void
    {
        $this->assertSame([], $this->store->findEach([]));
    }

    public function testStoredValueThatIsNotAStatusReadsAsNoStatus(): void
    {
        $this->store->recordFailure(self::SOURCE_STATUS_KEY, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);
        $storedKey = array_keys($this->pool->getValues())[0];
        $this->pool->save($this->pool->getItem($storedKey)->set('not a status'));

        $this->assertNull($this->store->find(self::SOURCE_STATUS_KEY));
    }

    public function testStatusExpiresAfterSevenDays(): void
    {
        $this->store->recordFailure(self::SOURCE_STATUS_KEY, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);
        $storedKey = array_keys($this->pool->getValues())[0];

        $expiry = $this->pool->getItem($storedKey)->getMetadata()['expiry'];

        $this->assertEqualsWithDelta(time() + 604_800, $expiry, 5);
    }

    public function testNothingThrowsAndAWarningWithoutTheSourceStatusKeyIsLoggedWhenThePoolFails(): void
    {
        $store = new GeolocationSourceStatusStore($this->createFailingPool(), $this->logger, $this->clock);

        $store->recordReceivedPosition(self::SOURCE_STATUS_KEY, new Coordinates(48.1, 2.1));
        $store->recordFailure(self::SOURCE_STATUS_KEY, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);
        $statusesBySourceStatusKey = $store->findEach([self::SOURCE_STATUS_KEY]);

        $this->assertSame([self::SOURCE_STATUS_KEY => null], $statusesBySourceStatusKey);
        $this->assertNull($store->find(self::SOURCE_STATUS_KEY));
        $logs = $this->logger->cleanLogs();
        $this->assertNotEmpty($logs);
        foreach ($logs as $log) {
            $this->assertSame('warning', $log[0]);
            $this->assertStringContainsString(RuntimeException::class, $log[1]);
            $this->assertStringNotContainsString('pool secret detail', $log[1]);
            $this->assertStringNotContainsString(self::SOURCE_STATUS_KEY, $log[1]);
        }
    }

    private function createFailingPool(): CacheItemPoolInterface
    {
        $failingPool = $this->createStub(CacheItemPoolInterface::class);
        $failingPool->method('getItem')->willThrowException(new RuntimeException('pool secret detail'));
        $failingPool->method('getItems')->willThrowException(new RuntimeException('pool secret detail'));

        return $failingPool;
    }
}
