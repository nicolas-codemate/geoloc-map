<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreFromFileCancelController extends AbstractController
{
    use RedirectsExpiredFormTrait;

    public function __construct(private readonly PendingConfigurationImportSession $pendingConfigurationImportSession)
    {
    }

    #[Route('/admin/backups/restore-from-file/cancel', name: 'admin_backup_restore_from_file_cancel', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('cancel-file-restore', $submittedToken)) {
            return $this->redirectToRouteWithExpiredFormMessage('admin_backup_restore_from_file_preview');
        }

        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Restore);
        $this->addFlash('success', "La restauration a été annulée : la configuration n'a pas changé.");

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }
}
