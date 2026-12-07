<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestinationStatus;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BackupDestinationStatusTest extends TestCase
{
    public function testNeverAttemptedStatusHasNoDateNorCause(): void
    {
        $status = BackupDestinationStatus::neverAttempted();

        $this->assertNull($status->lastAttemptedAt);
        $this->assertNull($status->lastSucceededAt);
        $this->assertNull($status->lastFailedAt);
        $this->assertNull($status->lastFailure);
    }

    public function testSuccessKeepsThePreviousFailureAndMovesTheLastAttempt(): void
    {
        $failedAt = $this->createUtcDate('2026-12-07 02:00:00');
        $succeededAt = $this->createUtcDate('2026-12-07 03:00:00');

        $status = BackupDestinationStatus::neverAttempted()
            ->withFailure($failedAt, BackupDestinationFailure::Unreachable)
            ->withSuccess($succeededAt);

        $this->assertSame($succeededAt, $status->lastAttemptedAt);
        $this->assertSame($succeededAt, $status->lastSucceededAt);
        $this->assertSame($failedAt, $status->lastFailedAt);
        $this->assertSame(BackupDestinationFailure::Unreachable, $status->lastFailure);
    }

    public function testFailureKeepsThePreviousSuccessAndMovesTheLastAttempt(): void
    {
        $succeededAt = $this->createUtcDate('2026-12-07 02:00:00');
        $failedAt = $this->createUtcDate('2026-12-07 03:00:00');

        $status = BackupDestinationStatus::neverAttempted()
            ->withSuccess($succeededAt)
            ->withFailure($failedAt, BackupDestinationFailure::PermissionDenied);

        $this->assertSame($failedAt, $status->lastAttemptedAt);
        $this->assertSame($succeededAt, $status->lastSucceededAt);
        $this->assertSame($failedAt, $status->lastFailedAt);
        $this->assertSame(BackupDestinationFailure::PermissionDenied, $status->lastFailure);
    }

    public function testEveryResultKeepsTheIdOfTheLastSentSnapshotAndSendingMovesOnlyThatId(): void
    {
        $sentBackupId = '20261207T020000.000000Z-modification-2maps';
        $status = BackupDestinationStatus::neverAttempted()->withSentBackup($sentBackupId);

        $this->assertNull($status->lastAttemptedAt);
        $this->assertSame($sentBackupId, $status->withFailure($this->createUtcDate('2026-12-07 03:00:00'), BackupDestinationFailure::MailRejected)->lastSentBackupId);
        $this->assertSame($sentBackupId, $status->withSuccess($this->createUtcDate('2026-12-07 03:00:00'))->lastSentBackupId);
        $this->assertSame($sentBackupId, $status->withInterruptedAttempt($this->createUtcDate('2026-12-07 03:00:00'))->lastSentBackupId);
    }

    public function testInterruptedAttemptMovesOnlyTheLastAttempt(): void
    {
        $succeededAt = $this->createUtcDate('2026-12-07 02:00:00');
        $failedAt = $this->createUtcDate('2026-12-07 03:00:00');
        $interruptedAt = $this->createUtcDate('2026-12-07 04:00:00');

        $status = BackupDestinationStatus::neverAttempted()
            ->withSuccess($succeededAt)
            ->withFailure($failedAt, BackupDestinationFailure::Unreachable)
            ->withInterruptedAttempt($interruptedAt);

        $this->assertSame($interruptedAt, $status->lastAttemptedAt);
        $this->assertSame($succeededAt, $status->lastSucceededAt);
        $this->assertSame($failedAt, $status->lastFailedAt);
        $this->assertSame(BackupDestinationFailure::Unreachable, $status->lastFailure);
    }

    #[DataProvider('inconsistentStatusProvider')]
    public function testInconsistentStatusIsRefused(
        ?DateTimeImmutable $lastAttemptedAt,
        ?DateTimeImmutable $lastSucceededAt,
        ?DateTimeImmutable $lastFailedAt,
        ?BackupDestinationFailure $lastFailure,
    ): void {
        $this->expectException(InvalidArgumentException::class);

        new BackupDestinationStatus($lastAttemptedAt, $lastSucceededAt, $lastFailedAt, $lastFailure);
    }

    /**
     * @return iterable<string, array{?DateTimeImmutable, ?DateTimeImmutable, ?DateTimeImmutable, ?BackupDestinationFailure}>
     */
    public static function inconsistentStatusProvider(): iterable
    {
        $date = new DateTimeImmutable('2026-12-07 02:00:00', new DateTimeZone('UTC'));

        yield 'failure date without cause' => [$date, null, $date, null];
        yield 'failure cause without date' => [$date, null, null, BackupDestinationFailure::Unreachable];
        yield 'success without last attempt' => [null, $date, null, null];
        yield 'failure without last attempt' => [null, null, $date, BackupDestinationFailure::Unreachable];
    }

    /**
     * @return iterable<string, array{BackupDestinationStatus, bool}>
     */
    public static function failureSinceLastSuccessProvider(): iterable
    {
        $earlierDate = new DateTimeImmutable('2026-12-07 02:00:00', new DateTimeZone('UTC'));
        $laterDate = new DateTimeImmutable('2026-12-07 03:00:00', new DateTimeZone('UTC'));
        $neverAttempted = BackupDestinationStatus::neverAttempted();

        yield 'never attempted' => [$neverAttempted, false];
        yield 'success only' => [$neverAttempted->withSuccess($earlierDate), false];
        yield 'failure only' => [$neverAttempted->withFailure($earlierDate, BackupDestinationFailure::Unreachable), true];
        yield 'failure then success' => [$neverAttempted->withFailure($earlierDate, BackupDestinationFailure::Unreachable)->withSuccess($laterDate), false];
        yield 'success then failure' => [$neverAttempted->withSuccess($earlierDate)->withFailure($laterDate, BackupDestinationFailure::Unreachable), true];
        yield 'interrupted attempt after a success' => [$neverAttempted->withSuccess($earlierDate)->withInterruptedAttempt($laterDate), false];
    }

    #[DataProvider('failureSinceLastSuccessProvider')]
    public function testFailureCountsAsCurrentOnlyWhenMoreRecentThanTheLastSuccess(BackupDestinationStatus $status, bool $expectedHasFailedSinceLastSuccess): void
    {
        $this->assertSame($expectedHasFailedSinceLastSuccess, $status->hasFailedSinceLastSuccess());
    }

    public function testDatesAreFormattedInTheGivenTimeZone(): void
    {
        $status = BackupDestinationStatus::neverAttempted()
            ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
            ->withFailure($this->createUtcDate('2026-07-14 22:30:05'), BackupDestinationFailure::Unreachable);

        $parisTimeZone = new DateTimeZone('Europe/Paris');
        $this->assertSame('07/12/2026 03:00:00', $status->formatLastSucceededAt($parisTimeZone));
        $this->assertSame('15/07/2026 00:30:05', $status->formatLastFailedAt($parisTimeZone));
    }

    public function testStatusWithoutSuccessHasNoSuccessDateToFormat(): void
    {
        $status = BackupDestinationStatus::neverAttempted()->withFailure($this->createUtcDate('2026-12-07 02:00:00'), BackupDestinationFailure::Unreachable);

        $this->expectException(LogicException::class);

        $status->formatLastSucceededAt(new DateTimeZone('Europe/Paris'));
    }

    public function testStatusWithoutFailureHasNoFailureDateToFormat(): void
    {
        $status = BackupDestinationStatus::neverAttempted()->withSuccess($this->createUtcDate('2026-12-07 02:00:00'));

        $this->expectException(LogicException::class);

        $status->formatLastFailedAt(new DateTimeZone('Europe/Paris'));
    }

    private function createUtcDate(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }
}
