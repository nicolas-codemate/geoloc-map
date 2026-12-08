<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestinationStatus;
use App\Model\EmailRecipientDeliveryStatus;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BackupDestinationStatusTest extends TestCase
{
    private const string FIRST_BACKUP_ID = '20261207T010000.000000Z-modification-2maps';

    private const string SECOND_BACKUP_ID = '20261207T020000.000000Z-modification-2maps';

    private const string THIRD_BACKUP_ID = '20261207T030000.000000Z-modification-2maps';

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

    public function testEveryResultKeepsTheStatusOfEachRecipientAndSettingARecipientMovesOnlyThatRecipient(): void
    {
        $recipientStatus = new EmailRecipientDeliveryStatus('20261207T020000.000000Z-modification-2maps', null, null);
        $status = BackupDestinationStatus::neverAttempted()->withRecipientStatus('ops@example.com', $recipientStatus);

        $this->assertNull($status->lastAttemptedAt);
        $this->assertSame($recipientStatus, $status->findRecipientStatus('ops@example.com'));
        $this->assertNull($status->findRecipientStatus('tech@example.com'));
        $this->assertSame(['ops@example.com' => $recipientStatus], $status->withFailure($this->createUtcDate('2026-12-07 03:00:00'), BackupDestinationFailure::MailRejected)->emailRecipientStatuses);
        $this->assertSame(['ops@example.com' => $recipientStatus], $status->withSuccess($this->createUtcDate('2026-12-07 03:00:00'))->emailRecipientStatuses);
        $this->assertSame(['ops@example.com' => $recipientStatus], $status->withInterruptedAttempt($this->createUtcDate('2026-12-07 03:00:00'))->emailRecipientStatuses);
    }

    public function testRefusedRecipientAddressesAreListedInOrder(): void
    {
        $refusedAt = $this->createUtcDate('2026-12-07 03:00:00');
        $status = BackupDestinationStatus::neverAttempted()
            ->withRecipientStatus('zz@example.org', EmailRecipientDeliveryStatus::neverSent()->withRefusal($refusedAt, self::FIRST_BACKUP_ID))
            ->withRecipientStatus('ops@example.com', EmailRecipientDeliveryStatus::neverSent())
            ->withRecipientStatus('aa@example.org', EmailRecipientDeliveryStatus::neverSent()->withRefusal($refusedAt, self::FIRST_BACKUP_ID));

        $this->assertSame(['aa@example.org', 'zz@example.org'], $status->listRefusedRecipientAddresses());
        $this->assertSame([], BackupDestinationStatus::neverAttempted()->listRefusedRecipientAddresses());
    }

    public function testCarryOverKeepsTheConfiguredRecipientsAndRestartsTheDates(): void
    {
        $deliveredStatus = new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null);
        $refusedStatus = new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, $this->createUtcDate('2026-12-07 03:00:00'));
        $status = BackupDestinationStatus::neverAttempted()
            ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
            ->withRecipientStatus('ops@example.com', $deliveredStatus)
            ->withRecipientStatus('tech@example.com', $refusedStatus);

        $carriedOverStatus = $status->carriedOverToRecipients(['ops@example.com', 'tech@example.com']);

        $this->assertNull($carriedOverStatus->lastAttemptedAt);
        $this->assertNull($carriedOverStatus->lastSucceededAt);
        $this->assertSame($deliveredStatus, $carriedOverStatus->findRecipientStatus('ops@example.com'));
        $this->assertSame($refusedStatus, $carriedOverStatus->findRecipientStatus('tech@example.com'));
    }

    public function testCarryOverGivesANewRecipientTheNewestSnapshotOnlyWhenNoRefusedRecipientWasRemoved(): void
    {
        $status = BackupDestinationStatus::neverAttempted()
            ->withRecipientStatus('ops@example.com', new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null))
            ->withRecipientStatus('gone@example.com', new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null));

        $carriedOverStatus = $status->carriedOverToRecipients(['ops@example.com', 'new@example.com']);

        $this->assertSame(['ops@example.com', 'new@example.com'], array_keys($carriedOverStatus->emailRecipientStatuses));
        $this->assertEquals(EmailRecipientDeliveryStatus::neverSent(), $carriedOverStatus->findRecipientStatus('new@example.com'));
    }

    public function testCarryOverGivesANewRecipientTheEarliestBoundOfTheRemovedRefusedRecipients(): void
    {
        $refusedAt = $this->createUtcDate('2026-12-07 03:00:00');
        $status = BackupDestinationStatus::neverAttempted()
            ->withRecipientStatus('ops@example.com', new EmailRecipientDeliveryStatus(self::THIRD_BACKUP_ID, null, null))
            ->withRecipientStatus('typo-late@example.org', new EmailRecipientDeliveryStatus(self::SECOND_BACKUP_ID, null, $refusedAt))
            ->withRecipientStatus('typo-early@example.org', new EmailRecipientDeliveryStatus(null, self::FIRST_BACKUP_ID, $refusedAt))
            ->withRecipientStatus('removed-accepted@example.org', new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null));

        $carriedOverStatus = $status->carriedOverToRecipients(['ops@example.com', 'fixed@example.org', 'fixed-too@example.org']);

        $expectedStatus = new EmailRecipientDeliveryStatus(null, self::FIRST_BACKUP_ID, null);
        $this->assertEquals($expectedStatus, $carriedOverStatus->findRecipientStatus('fixed@example.org'));
        $this->assertEquals($expectedStatus, $carriedOverStatus->findRecipientStatus('fixed-too@example.org'));
        $this->assertSame(self::THIRD_BACKUP_ID, $carriedOverStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
    }

    public function testCarryOverAfterAMailRejectedByAnOldVersionGivesANewRecipientTheBoundOfTheRemovedRecipients(): void
    {
        $status = BackupDestinationStatus::neverAttempted()
            ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
            ->withFailure($this->createUtcDate('2026-12-07 03:00:00'), BackupDestinationFailure::MailRejected)
            ->withRecipientStatus('ops@example.com', new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null))
            ->withRecipientStatus('bad@example.org', new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null));

        $carriedOverStatus = $status->carriedOverToRecipients(['ops@example.com', 'good@example.org']);

        $this->assertEquals(new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null), $carriedOverStatus->findRecipientStatus('good@example.org'));
    }

    /**
     * @return iterable<string, array{BackupDestinationStatus}>
     */
    public static function statusWhoseLastAttemptRefusedNoRecipientProvider(): iterable
    {
        $recipientStatus = new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, null, null);

        yield 'failure that no recipient causes' => [
            BackupDestinationStatus::neverAttempted()
                ->withFailure(new DateTimeImmutable('2026-12-07 03:00:00', new DateTimeZone('UTC')), BackupDestinationFailure::MailServerUnreachable)
                ->withRecipientStatus('gone@example.org', $recipientStatus),
        ];
        yield 'rejected mail followed by a success' => [
            BackupDestinationStatus::neverAttempted()
                ->withFailure(new DateTimeImmutable('2026-12-07 03:00:00', new DateTimeZone('UTC')), BackupDestinationFailure::MailRejected)
                ->withSuccess(new DateTimeImmutable('2026-12-07 04:00:00', new DateTimeZone('UTC')))
                ->withRecipientStatus('gone@example.org', $recipientStatus),
        ];
    }

    #[DataProvider('statusWhoseLastAttemptRefusedNoRecipientProvider')]
    public function testCarryOverGivesANewRecipientTheNewestSnapshotOnlyWhenTheLastAttemptRefusedNoRecipient(BackupDestinationStatus $status): void
    {
        $carriedOverStatus = $status->carriedOverToRecipients(['new@example.org']);

        $this->assertEquals(EmailRecipientDeliveryStatus::neverSent(), $carriedOverStatus->findRecipientStatus('new@example.org'));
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
