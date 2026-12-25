<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Form\ExpiredFormMessage;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationPendingConfigurationCancelController extends AbstractController
{
    use RedirectsWithFlashTrait;

    public function __construct(private readonly PendingConfigurationImportSession $pendingConfigurationImportSession)
    {
    }

    #[Route(
        '/admin/configuration/import/cancel',
        name: 'admin_configuration_import_cancel',
        defaults: ['purpose' => PendingConfigurationPurpose::Import->value],
        methods: ['POST'],
    )]
    #[Route(
        '/admin/backups/restore-from-file/cancel',
        name: 'admin_backup_restore_from_file_cancel',
        defaults: ['purpose' => PendingConfigurationPurpose::Restore->value],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, PendingConfigurationPurpose $purpose): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid($purpose->getCancellationTokenId(), $submittedToken)) {
            return $this->redirectWithFlash('error', ExpiredFormMessage::TEXT, $purpose->getPreviewRouteName());
        }

        $this->pendingConfigurationImportSession->discard($purpose);
        $cancelledMessage = match ($purpose) {
            PendingConfigurationPurpose::Import => "L'import a été annulé : la configuration n'a pas changé.",
            PendingConfigurationPurpose::Restore => "La restauration a été annulée : la configuration n'a pas changé.",
        };

        return $this->redirectWithFlash('success', $cancelledMessage, $purpose->getUploadPageRouteName());
    }
}
