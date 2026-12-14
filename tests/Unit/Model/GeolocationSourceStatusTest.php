<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Enum\GeolocationSourceFailure;
use App\Model\Coordinates;
use App\Model\GeolocationSourceStatus;
use App\Tests\Support\UtcDateTrait;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;

class GeolocationSourceStatusTest extends TestCase
{
    use UtcDateTrait;

    public function testNoPositionReceivedStatusHasNeitherPositionNorFailure(): void
    {
        $status = GeolocationSourceStatus::noPositionReceived();

        $this->assertNull($status->lastReceivedPosition);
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
        $this->assertNull($status->lastReceivedPosition);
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

    public function testFailureKeepsTheLastReceivedPosition(): void
    {
        $receivedPosition = new Coordinates(48.1, 2.1, new DatePoint('2026-12-12 09:00:00'));

        $status = GeolocationSourceStatus::noPositionReceived()
            ->withReceivedPosition($receivedPosition)
            ->withFailure($this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::Unreachable, null);

        $this->assertSame($receivedPosition, $status->lastReceivedPosition);
    }

    public function testReceivedPositionClearsTheFailure(): void
    {
        $newPosition = new Coordinates(48.2, 2.2, new DatePoint('2026-12-12 11:00:00'));

        $status = GeolocationSourceStatus::noPositionReceived()
            ->withFailure($this->createUtcDate('2026-12-12 10:00:00'), GeolocationSourceFailure::HttpStatus, 500)
            ->withReceivedPosition($newPosition);

        $this->assertFalse($status->isFailing());
        $this->assertNull($status->failingSince);
        $this->assertNull($status->lastFailure);
        $this->assertNull($status->lastFailureHttpStatusCode);
        $this->assertSame($newPosition, $status->lastReceivedPosition);
    }

    public function testTwoStatusesWithAPositionShowTheSameStateWhateverTheirPositions(): void
    {
        $firstStatus = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition(new Coordinates(48.1, 2.1, new DatePoint('2026-12-12 09:00:00')));
        $secondStatus = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition(new Coordinates(49.0, 3.0, new DatePoint('2026-12-12 09:00:30')));

        $this->assertTrue($firstStatus->showsTheSameStateAs($secondStatus));
    }

    public function testStatusWithAPositionAndStatusWithoutPositionShowAnotherState(): void
    {
        $statusWithPosition = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition(new Coordinates(48.1, 2.1));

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
        $statusWithPosition = GeolocationSourceStatus::noPositionReceived()->withReceivedPosition(new Coordinates(48.1, 2.1));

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
