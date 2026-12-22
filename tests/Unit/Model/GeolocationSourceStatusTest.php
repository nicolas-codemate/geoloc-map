<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Enum\GeolocationSourceFailure;
use App\Model\GeolocationSourceStatus;
use App\Tests\Support\UtcDateTrait;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class GeolocationSourceStatusTest extends TestCase
{
    use UtcDateTrait;

    public function testNoPositionReceivedStatusHasNeitherPositionNorFailure(): void
    {
        $status = GeolocationSourceStatus::noPositionReceived();

        $this->assertNull($status->lastPositionReceivedAt);
        $this->assertNull($status->failingSince);
        $this->assertNull($status->lastFailure);
        $this->assertNull($status->lastFailureHttpStatusCode);
        $this->assertFalse($status->isFailing());
    }

    public function testFirstFailureStartsTheFailingPeriod(): void
    {
        $failedAt = $this->createUtcDate('2026-12-12 10:00:00');

        $status = GeolocationSourceStatus::noPositionReceived()->withFailure($failedAt, GeolocationSourceFailure::HttpStatus, 401);

        $this->assertTrue($status->isFailing());
        $this->assertSame($failedAt, $status->failingSince);
        $this->assertSame(GeolocationSourceFailure::HttpStatus, $status->lastFailure);
        $this->assertSame(401, $status->lastFailureHttpStatusCode);
        $this->assertNull($status->lastPositionReceivedAt);
    }

    public function testNextFailureKeepsTheEarlierStartAndTakesTheNewCause(): void
    {
        $firstFailedAt = $this->createUtcDate('2026-12-12 10:00:00');
        $secondFailedAt = $this->createUtcDate('2026-12-12 10:12:00');

        $status = GeolocationSourceStatus::noPositionReceived()
            ->withFailure($firstFailedAt, GeolocationSourceFailure::HttpStatus, 401)
            ->withFailure($secondFailedAt, GeolocationSourceFailure::Unreachable, null);

        $this->assertSame($firstFailedAt, $status->failingSince);
        $this->assertSame(GeolocationSourceFailure::Unreachable, $status->lastFailure);
        $this->assertNull($status->lastFailureHttpStatusCode);
    }

    public function testFailureKeepsTheDateOfTheLastPosition(): void
    {
        $receivedAt = $this->createUtcDate('2026-12-12 09:00:00');

        $status = GeolocationSourceStatus::noPositionReceived()
            ->withReceivedPosition($receivedAt)
            ->withFailure($this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);

        $this->assertSame($receivedAt, $status->lastPositionReceivedAt);

        $statusAfterASecondFailure = $status->withFailure($this->createUtcDate('2026-12-12 10:12:00'), GeolocationSourceFailure::Unreachable, null);

        $this->assertSame($receivedAt, $statusAfterASecondFailure->lastPositionReceivedAt);
    }

    public function testReceivedPositionClearsTheFailure(): void
    {
        $newlyReceivedAt = $this->createUtcDate('2026-12-12 11:00:00');

        $status = GeolocationSourceStatus::noPositionReceived()
            ->withFailure($this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::HttpStatus, 500)
            ->withReceivedPosition($newlyReceivedAt);

        $this->assertFalse($status->isFailing());
        $this->assertNull($status->failingSince);
        $this->assertNull($status->lastFailure);
        $this->assertNull($status->lastFailureHttpStatusCode);
        $this->assertSame($newlyReceivedAt, $status->lastPositionReceivedAt);
    }

    public function testTwoStatusesWithAPositionShowTheSameStateWhateverTheirDates(): void
    {
        $firstStatus = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition($this->createUtcDate('2026-12-12 09:00:00'));
        $secondStatus = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition($this->createUtcDate('2026-12-12 09:00:30'));

        $this->assertTrue($firstStatus->showsTheSameStateAs($secondStatus));
    }

    public function testStatusWithAPositionAndStatusWithoutPositionShowAnotherState(): void
    {
        $statusWithPosition = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition($this->createUtcDate('2026-12-12 09:00:00'));

        $this->assertFalse($statusWithPosition->showsTheSameStateAs(GeolocationSourceStatus::noPositionReceived()));
        $this->assertFalse(GeolocationSourceStatus::noPositionReceived()->showsTheSameStateAs($statusWithPosition));
    }

    public function testTwoFailuresWithTheSameCauseAndHttpStatusShowTheSameStateWhateverTheirDates(): void
    {
        $firstStatus = GeolocationSourceStatus::noPositionReceived()
            ->withFailure($this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::HttpStatus, 401);
        $secondStatus = $firstStatus
            ->withFailure($this->createUtcDate('2026-12-12 10:30:00'), GeolocationSourceFailure::HttpStatus, 401);

        $this->assertTrue($firstStatus->showsTheSameStateAs($secondStatus));
    }

    public function testTwoFailuresWithAnotherCauseOrHttpStatusShowAnotherState(): void
    {
        $failedAt = $this->createUtcDate('2026-12-12 10:00:00');
        $unauthorizedStatus = GeolocationSourceStatus::noPositionReceived()->withFailure($failedAt, GeolocationSourceFailure::HttpStatus, 401);

        $this->assertFalse($unauthorizedStatus->showsTheSameStateAs($unauthorizedStatus->withFailure($failedAt, GeolocationSourceFailure::HttpStatus, 500)));
        $this->assertFalse($unauthorizedStatus->showsTheSameStateAs($unauthorizedStatus->withFailure($failedAt, GeolocationSourceFailure::Unreachable, null)));
    }

    public function testFailureAndPositionShowAnotherState(): void
    {
        $failingStatus = GeolocationSourceStatus::noPositionReceived()
            ->withFailure($this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);
        $statusWithPosition = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition($this->createUtcDate('2026-12-12 09:00:00'));

        $this->assertFalse($failingStatus->showsTheSameStateAs($statusWithPosition));
        $this->assertFalse($statusWithPosition->showsTheSameStateAs($failingStatus));
    }

    public function testFailingSinceWithoutCauseIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new GeolocationSourceStatus(null, $this->createUtcDate('2026-12-12 10:00:00'), null, null);
    }

    public function testCauseWithoutFailingSinceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new GeolocationSourceStatus(null, null, GeolocationSourceFailure::Unreachable, null);
    }
}
