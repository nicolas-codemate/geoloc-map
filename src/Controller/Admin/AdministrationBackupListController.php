<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ConfigurationBackupRestoreType;
use App\Service\BackupDestinationOverviewProvider;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\ScheduledConfigurationBackupRunStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupListController extends AbstractController
{
    public function __construct(
        private readonly ConfigurationBackupStore $configurationBackupStore,
        private readonly ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
        private readonly ScheduledConfigurationBackupRunStore $scheduledConfigurationBackupRunStore,
        private readonly BackupDestinationOverviewProvider $backupDestinationOverviewProvider,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/backups', name: 'admin_backups', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $restoreForm = $this->createForm(ConfigurationBackupRestoreType::class, null, [
            'action' => $this->generateUrl('admin_backup_restore_from_file'),
        ]);
        $now = $this->clock->now();

        return $this->render('admin/backup/index.html.twig', [
            'backups' => $this->configurationBackupStore->list(),
            'now' => $now,
            'timeZone' => $now->getTimezone(),
            'retentionCount' => $this->configurationBackupRetentionCount->resolve(),
            'lastScheduledBackupRun' => $this->scheduledConfigurationBackupRunStore->findLast(),
            'backupDestinationOverviews' => $this->backupDestinationOverviewProvider->listOverviews(),
            'restoreForm' => $restoreForm,
            'refusedFileErrors' => [],
        ]);
    }
}
