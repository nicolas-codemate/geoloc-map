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

    private const string MAP_NAME = 'Delivery vans';
    private const string OBJECT_NAME = 'Van 1';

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

    public function testObjectNeverReachedHasNoStatus(): void
    {
        $this->assertNull($this->store->find(self::MAP_NAME, self::OBJECT_NAME));
    }

    public function testReceivedPositionIsFoundWithItsDate(): void
    {
        $receivedPosition = new Coordinates(48.1, 2.1, new DatePoint('2026-12-12 10:00:00'));

        $this->store->recordReceivedPosition(self::MAP_NAME, self::OBJECT_NAME, $receivedPosition, $this->clock->now());

        $status = $this->store->find(self::MAP_NAME, self::OBJECT_NAME);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertFalse($status->isFailing());
        $this->assertEquals($receivedPosition, $status->lastReceivedPosition);
        $this->assertEquals(new DatePoint('2026-12-12 10:00:00'), $status->lastReceivedPosition?->dateTime);
    }

    public function testFailureIsFoundWithItsCauseAndItsStartDateKeptByTheNextFailure(): void
    {
        $firstFailedAt = $this->createUtcDate('2026-12-12 10:00:00');
        $secondFailedAt = $this->createUtcDate('2026-12-12 10:12:00');

        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $firstFailedAt, GeolocationSourceFailure::HttpStatus, 401, $this->clock->now());
        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $secondFailedAt, GeolocationSourceFailure::HttpStatus, 401, $this->clock->now());

        $status = $this->store->find(self::MAP_NAME, self::OBJECT_NAME);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertTrue($status->isFailing());
        $this->assertEquals($firstFailedAt, $status->failingSince);
        $this->assertSame(GeolocationSourceFailure::HttpStatus, $status->lastFailure);
        $this->assertSame(401, $status->lastFailureHttpStatusCode);
    }

    public function testReceivedPositionAfterFailuresClearsThemAndKeepsTheNewPosition(): void
    {
        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());
        $newPosition = new Coordinates(48.2, 2.2, new DatePoint('2026-12-12 10:05:00'));

        $this->store->recordReceivedPosition(self::MAP_NAME, self::OBJECT_NAME, $newPosition, $this->clock->now());

        $status = $this->store->find(self::MAP_NAME, self::OBJECT_NAME);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertFalse($status->isFailing());
        $this->assertEquals($newPosition, $status->lastReceivedPosition);
    }

    public function testFailureAfterAPositionKeepsThePosition(): void
    {
        $receivedPosition = new Coordinates(48.1, 2.1, new DatePoint('2026-12-12 10:00:00'));
        $this->store->recordReceivedPosition(self::MAP_NAME, self::OBJECT_NAME, $receivedPosition, $this->clock->now());

        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:05:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());

        $status = $this->store->find(self::MAP_NAME, self::OBJECT_NAME);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertTrue($status->isFailing());
        $this->assertEquals($receivedPosition, $status->lastReceivedPosition);
    }

    public function testStatusesAreSeparatedByMapAndByObject(): void
    {
        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());

        $this->assertNull($this->store->find(self::MAP_NAME, 'Van 2'));
        $this->assertNull($this->store->find('Other map', self::OBJECT_NAME));
    }

    public function testFindEachReturnsEveryNameWithItsStatusOrNull(): void
    {
        $this->store->recordFailure(self::MAP_NAME, 'Van 1', $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());

        $statusesByObjectName = $this->store->findEach(self::MAP_NAME, ['Van 1', 'Van 2']);

        $this->assertSame(['Van 1', 'Van 2'], array_keys($statusesByObjectName));
        $this->assertInstanceOf(GeolocationSourceStatus::class, $statusesByObjectName['Van 1']);
        $this->assertNull($statusesByObjectName['Van 2']);
    }

    public function testFindEachWithoutNameReturnsNothing(): void
    {
        $this->assertSame([], $this->store->findEach(self::MAP_NAME, []));
    }

    public function testForgottenStatusIsNoLongerFound(): void
    {
        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());

        $this->store->forget(self::MAP_NAME, self::OBJECT_NAME);

        $this->assertNull($this->store->find(self::MAP_NAME, self::OBJECT_NAME));
    }

    public function testForgetEachClearsEveryNamedObjectOfTheMapOnly(): void
    {
        foreach ([self::OBJECT_NAME, 'Van 2', 'Van 3'] as $objectName) {
            $this->store->recordFailure(self::MAP_NAME, $objectName, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());
        }
        $this->store->recordFailure('Other map', self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());

        $this->store->forgetEach(self::MAP_NAME, [self::OBJECT_NAME, 'Van 2']);

        $this->assertNull($this->store->find(self::MAP_NAME, self::OBJECT_NAME));
        $this->assertNull($this->store->find(self::MAP_NAME, 'Van 2'));
        $this->assertInstanceOf(GeolocationSourceStatus::class, $this->store->find(self::MAP_NAME, 'Van 3'));
        $this->assertInstanceOf(GeolocationSourceStatus::class, $this->store->find('Other map', self::OBJECT_NAME));
    }

    public function testAnswerOfASourceReadBeforeTheStatusWasForgottenIsNotRecorded(): void
    {
        $definitionReadBeforeTheSave = $this->clock->now();
        $this->clock->sleep(1);
        $this->store->forget(self::MAP_NAME, self::OBJECT_NAME);

        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->clock->now(), GeolocationSourceFailure::HttpStatus, 500, $definitionReadBeforeTheSave);
        $this->store->recordReceivedPosition(self::MAP_NAME, self::OBJECT_NAME, new Coordinates(48.1, 2.1, $this->clock->now()), $definitionReadBeforeTheSave);

        $this->assertNull($this->store->find(self::MAP_NAME, self::OBJECT_NAME));
    }

    public function testAnswerOfASourceReadOnceTheStatusWasForgottenIsRecordedAndTheLaterAnswerOfAFormerSourceIsNot(): void
    {
        $definitionReadBeforeTheSave = $this->clock->now();
        $this->clock->sleep(1);
        $this->store->forget(self::MAP_NAME, self::OBJECT_NAME);
        $this->clock->sleep(1);
        $receivedPosition = new Coordinates(48.2, 2.2, $this->clock->now());

        $this->store->recordReceivedPosition(self::MAP_NAME, self::OBJECT_NAME, $receivedPosition, $this->clock->now());
        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->clock->now(), GeolocationSourceFailure::HttpStatus, 500, $definitionReadBeforeTheSave);

        $status = $this->store->find(self::MAP_NAME, self::OBJECT_NAME);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);
        $this->assertFalse($status->isFailing());
        $this->assertEquals($receivedPosition, $status->lastReceivedPosition);
    }

    public function testStoredValueThatIsNotAStatusReadsAsNoStatus(): void
    {
        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());
        $storedKey = array_keys($this->pool->getValues())[0];
        $this->pool->save($this->pool->getItem($storedKey)->set('not a status'));

        $this->assertNull($this->store->find(self::MAP_NAME, self::OBJECT_NAME));
    }

    public function testStatusExpiresAfterSevenDays(): void
    {
        $this->store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());
        $storedKey = array_keys($this->pool->getValues())[0];

        $expiry = $this->pool->getItem($storedKey)->getMetadata()['expiry'];

        $this->assertEqualsWithDelta(time() + 604_800, $expiry, 5);
    }

    public function testNothingThrowsAndAWarningWithoutTheObjectDataIsLoggedWhenThePoolFails(): void
    {
        $store = new GeolocationSourceStatusStore($this->createFailingPool(), $this->logger, $this->clock);

        $store->recordReceivedPosition(self::MAP_NAME, self::OBJECT_NAME, new Coordinates(48.1, 2.1), $this->clock->now());
        $store->recordFailure(self::MAP_NAME, self::OBJECT_NAME, $this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null, $this->clock->now());
        $statusesByObjectName = $store->findEach(self::MAP_NAME, [self::OBJECT_NAME]);
        $store->forget(self::MAP_NAME, self::OBJECT_NAME);

        $this->assertSame([self::OBJECT_NAME => null], $statusesByObjectName);
        $this->assertNull($store->find(self::MAP_NAME, self::OBJECT_NAME));
        $logs = $this->logger->cleanLogs();
        $this->assertNotEmpty($logs);
        foreach ($logs as $log) {
            $this->assertSame('warning', $log[0]);
            $this->assertStringContainsString(RuntimeException::class, $log[1]);
            $this->assertStringNotContainsString('pool secret detail', $log[1]);
        }
    }

    private function createFailingPool(): CacheItemPoolInterface
    {
        $failingPool = $this->createStub(CacheItemPoolInterface::class);
        $failingPool->method('getItem')->willThrowException(new RuntimeException('pool secret detail'));
        $failingPool->method('getItems')->willThrowException(new RuntimeException('pool secret detail'));
        $failingPool->method('deleteItem')->willThrowException(new RuntimeException('pool secret detail'));

        return $failingPool;
    }
}
