<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\BackupDestinationOverviewProvider;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupScheduleDescriber;
use App\Service\ConfigurationBackupStore;
use App\Service\ScheduledConfigurationBackupRunStore;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormInterface;

final readonly class BackupListPageVariables
{
    public function __construct(
        private ConfigurationBackupStore $configurationBackupStore,
        private ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
        private ScheduledConfigurationBackupRunStore $scheduledConfigurationBackupRunStore,
        private BackupDestinationOverviewProvider $backupDestinationOverviewProvider,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $refusedFileErrors
     *
     * @return array<string, mixed>
     */
    public function build(FormInterface $restoreForm, array $refusedFileErrors): array
    {
        $now = $this->clock->now();
        $lastScheduledBackupRun = $this->scheduledConfigurationBackupRunStore->findLast();
        $scheduledBackupFrequency = null === $lastScheduledBackupRun
            ? null
            : ConfigurationBackupScheduleDescriber::describeInFrench($lastScheduledBackupRun->scheduleExpression);

        return [
            'backups' => $this->configurationBackupStore->list(),
            'now' => $now,
            'timeZone' => $now->getTimezone(),
            'retentionCount' => $this->configurationBackupRetentionCount->resolve(),
            'lastScheduledBackupRun' => $lastScheduledBackupRun,
            'scheduledBackupFrequency' => $scheduledBackupFrequency,
            'backupDestinationOverviews' => $this->backupDestinationOverviewProvider->listOverviews(),
            'restoreForm' => $restoreForm,
            'refusedFileErrors' => $refusedFileErrors,
        ];
    }
}
