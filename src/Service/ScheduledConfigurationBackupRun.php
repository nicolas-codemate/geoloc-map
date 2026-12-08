<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

final readonly class ScheduledConfigurationBackupRun
{
    private const string DISPLAYED_DATE_FORMAT = 'd/m/Y H:i:s';

    // A run starts on time give or take the worker's polling, so a short delay is not reported as overdue.
    private const string OVERDUE_TOLERANCE = '-1 hour';

    /**
     * @param DateTimeImmutable|null $ranAt null when the scheduler service started but has not run yet
     * @param ConfigurationBackupRecordingStatus|null $status null when $ranAt is null, set otherwise
     * @param DateTimeImmutable $nextRunAt moved forward by each completed run only, so a stopped scheduler leaves it in the past
     * @param string|null $scheduleExpression the cron expression $nextRunAt was computed from, null for a file written before it was stored
     */
    public function __construct(
        public ?DateTimeImmutable $ranAt,
        public ?ConfigurationBackupRecordingStatus $status,
        public DateTimeImmutable $nextRunAt,
        public ?string $scheduleExpression,
    ) {
        $hasRanAt = null !== $ranAt;
        $hasStatus = null !== $status;
        if ($hasRanAt !== $hasStatus) {
            throw new InvalidArgumentException('A scheduled backup run has both a date and a result, or neither.');
        }
    }

    public function isOverdue(DateTimeImmutable $now): bool
    {
        return $this->nextRunAt < $now->modify(self::OVERDUE_TOLERANCE);
    }

    public function formatRanAt(DateTimeZone $timeZone): string
    {
        $ranAt = $this->ranAt ?? throw new LogicException('A scheduled backup that has not run yet has no run date.');

        return $ranAt->setTimezone($timeZone)->format(self::DISPLAYED_DATE_FORMAT);
    }

    public function formatNextRunAt(DateTimeZone $timeZone): string
    {
        return $this->nextRunAt->setTimezone($timeZone)->format(self::DISPLAYED_DATE_FORMAT);
    }

    public function getFrenchResultLabel(): string
    {
        return match ($this->status) {
            null => throw new LogicException('A scheduled backup that has not run yet has no result.'),
            ConfigurationBackupRecordingStatus::Created => 'sauvegarde créée',
            ConfigurationBackupRecordingStatus::IdenticalToNewest => 'configuration identique à la dernière sauvegarde, aucun fichier créé',
            ConfigurationBackupRecordingStatus::EmptyConfiguration => 'aucune carte, aucun fichier créé',
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => 'échec, des objets ne peuvent pas être déchiffrés',
            ConfigurationBackupRecordingStatus::Failed => "échec, l'erreur est journalisée",
        };
    }
}
