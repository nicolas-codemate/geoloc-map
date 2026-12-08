<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\EmailRecipientDeliveryStatus;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class EmailRecipientDeliveryStatusTest extends TestCase
{
    private const string FIRST_BACKUP_ID = '20261207T010000.000000Z-modification-2maps';

    private const string SECOND_BACKUP_ID = '20261207T020000.000000Z-modification-2maps';

    private const string THIRD_BACKUP_ID = '20261207T030000.000000Z-modification-2maps';

    public function testARecipientThatNeverReceivedAnythingIsDueTheNewestSnapshotOnly(): void
    {
        $status = EmailRecipientDeliveryStatus::neverSent();

        $this->assertFalse($status->isDueBackup(self::FIRST_BACKUP_ID, self::SECOND_BACKUP_ID));
        $this->assertTrue($status->isDueBackup(self::SECOND_BACKUP_ID, self::SECOND_BACKUP_ID));
    }

    public function testARecipientIsDueTheSnapshotsAfterTheLastSentOne(): void
    {
        $status = EmailRecipientDeliveryStatus::neverSent()->withDeliveredBackup(self::SECOND_BACKUP_ID);

        $this->assertFalse($status->isDueBackup(self::FIRST_BACKUP_ID, self::THIRD_BACKUP_ID));
        $this->assertFalse($status->isDueBackup(self::SECOND_BACKUP_ID, self::THIRD_BACKUP_ID));
        $this->assertTrue($status->isDueBackup(self::THIRD_BACKUP_ID, self::THIRD_BACKUP_ID));
    }

    public function testARecipientRefusedBeforeAnyDeliveryIsDueEverySnapshotFromTheFirstMissedOne(): void
    {
        $status = EmailRecipientDeliveryStatus::neverSent()->withRefusal($this->createUtcDate(), self::SECOND_BACKUP_ID);

        $this->assertTrue($status->isRefused());
        $this->assertSame(self::SECOND_BACKUP_ID, $status->firstMissedBackupId);
        $this->assertFalse($status->isDueBackup(self::FIRST_BACKUP_ID, self::THIRD_BACKUP_ID));
        $this->assertTrue($status->isDueBackup(self::SECOND_BACKUP_ID, self::THIRD_BACKUP_ID));
        $this->assertTrue($status->isDueBackup(self::THIRD_BACKUP_ID, self::THIRD_BACKUP_ID));
    }

    public function testASecondRefusalKeepsTheFirstMissedSnapshot(): void
    {
        $status = EmailRecipientDeliveryStatus::neverSent()
            ->withRefusal($this->createUtcDate(), self::FIRST_BACKUP_ID)
            ->withRefusal($this->createUtcDate(), self::SECOND_BACKUP_ID);

        $this->assertSame(self::FIRST_BACKUP_ID, $status->firstMissedBackupId);
    }

    public function testARefusalAfterADeliveryKeepsTheLastSentSnapshotAsTheBound(): void
    {
        $status = EmailRecipientDeliveryStatus::neverSent()
            ->withDeliveredBackup(self::FIRST_BACKUP_ID)
            ->withRefusal($this->createUtcDate(), self::SECOND_BACKUP_ID);

        $this->assertSame(self::FIRST_BACKUP_ID, $status->lastSentBackupId);
        $this->assertNull($status->firstMissedBackupId);
        $this->assertTrue($status->isRefused());
    }

    public function testADeliveryClearsTheRefusalAndTheFirstMissedSnapshot(): void
    {
        $status = EmailRecipientDeliveryStatus::neverSent()
            ->withRefusal($this->createUtcDate(), self::FIRST_BACKUP_ID)
            ->withDeliveredBackup(self::THIRD_BACKUP_ID);

        $this->assertFalse($status->isRefused());
        $this->assertNull($status->firstMissedBackupId);
        $this->assertSame(self::THIRD_BACKUP_ID, $status->lastSentBackupId);
    }

    public function testWithoutRefusalKeepsTheBounds(): void
    {
        $status = EmailRecipientDeliveryStatus::neverSent()->withRefusal($this->createUtcDate(), self::FIRST_BACKUP_ID)->withoutRefusal();

        $this->assertFalse($status->isRefused());
        $this->assertSame(self::FIRST_BACKUP_ID, $status->firstMissedBackupId);
    }

    public function testARecipientThatReceivedASnapshotHasNoFirstMissedSnapshot(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EmailRecipientDeliveryStatus(self::FIRST_BACKUP_ID, self::SECOND_BACKUP_ID, null);
    }

    public function testTheRecipientWhoseSnapshotsStartEarlierStartsBefore(): void
    {
        $sentFirst = EmailRecipientDeliveryStatus::neverSent()->withDeliveredBackup(self::FIRST_BACKUP_ID);
        $missedFirst = new EmailRecipientDeliveryStatus(null, self::FIRST_BACKUP_ID, null);
        $missedSecond = new EmailRecipientDeliveryStatus(null, self::SECOND_BACKUP_ID, null);
        $neverSent = EmailRecipientDeliveryStatus::neverSent();

        $this->assertTrue($missedFirst->startsBefore($sentFirst));
        $this->assertFalse($sentFirst->startsBefore($missedFirst));
        $this->assertTrue($sentFirst->startsBefore($missedSecond));
        $this->assertFalse($missedSecond->startsBefore($sentFirst));
        $this->assertTrue($missedSecond->startsBefore($neverSent));
        $this->assertFalse($neverSent->startsBefore($missedSecond));
        $this->assertFalse($neverSent->startsBefore($neverSent));
        $this->assertFalse($missedFirst->startsBefore($missedFirst));
    }

    public function testTheStartComparisonIsNegativePositiveOrZero(): void
    {
        $sentFirst = EmailRecipientDeliveryStatus::neverSent()->withDeliveredBackup(self::FIRST_BACKUP_ID);
        $missedSecond = new EmailRecipientDeliveryStatus(null, self::SECOND_BACKUP_ID, null);
        $neverSent = EmailRecipientDeliveryStatus::neverSent();

        $this->assertLessThan(0, $sentFirst->compareStart($missedSecond));
        $this->assertGreaterThan(0, $missedSecond->compareStart($sentFirst));
        $this->assertLessThan(0, $missedSecond->compareStart($neverSent));
        $this->assertGreaterThan(0, $neverSent->compareStart($missedSecond));
        $this->assertSame(0, $neverSent->compareStart(EmailRecipientDeliveryStatus::neverSent()));
        $this->assertSame(0, $missedSecond->compareStart(new EmailRecipientDeliveryStatus(null, self::SECOND_BACKUP_ID, null)));
    }

    private function createUtcDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-07 03:00:00', new DateTimeZone('UTC'));
    }
}
