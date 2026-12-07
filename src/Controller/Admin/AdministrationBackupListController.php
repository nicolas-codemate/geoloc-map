<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ConfigurationBackupRestoreType;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupListController extends AbstractController
{
    public function __construct(
        private readonly ConfigurationBackupStore $configurationBackupStore,
        private readonly ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/backups', name: 'admin_backups', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $restoreForm = $this->createForm(ConfigurationBackupRestoreType::class, null, [
            'action' => $this->generateUrl('admin_backup_restore_from_file'),
        ]);

        return $this->render('admin/backup/index.html.twig', [
            'backups' => $this->configurationBackupStore->list(),
            'timeZone' => $this->clock->now()->getTimezone(),
            'retentionCount' => $this->configurationBackupRetentionCount->resolve(),
            'restoreForm' => $restoreForm,
            'refusedFileErrors' => [],
        ]);
    }
}
