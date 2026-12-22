<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationPendingConfigurationCancelController extends AbstractController
{
    use RedirectsExpiredFormTrait;

    public function __construct(private readonly PendingConfigurationImportSession $pendingConfigurationImportSession)
    {
    }

    #[Route(
        '/admin/configuration/import/cancel',
        name: 'admin_configuration_import_cancel',
        defaults: ['purpose' => PendingConfigurationPurpose::Import->value],
        methods: ['POST'],
        priority: 1,
    )]
    #[Route(
        '/admin/backups/restore-from-file/cancel',
        name: 'admin_backup_restore_from_file_cancel',
        defaults: ['purpose' => PendingConfigurationPurpose::Restore->value],
        methods: ['POST'],
        priority: 1,
    )]
    public function __invoke(Request $request, PendingConfigurationPurpose $purpose): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid($purpose->getCancellationTokenId(), $submittedToken)) {
            return $this->redirectToRouteWithExpiredFormMessage($purpose->getPreviewRouteName());
        }

        $this->pendingConfigurationImportSession->discard($purpose);
        $this->addFlash('success', match ($purpose) {
            PendingConfigurationPurpose::Import => "L'import a été annulé : la configuration n'a pas changé.",
            PendingConfigurationPurpose::Restore => "La restauration a été annulée : la configuration n'a pas changé.",
        });

        return $this->redirectToRoute($purpose->getUploadPageRouteName(), [], Response::HTTP_SEE_OTHER);
    }
}
