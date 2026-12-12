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

class AdministrationConfigurationImportCancelController extends AbstractController
{
    public function __construct(private readonly PendingConfigurationImportSession $pendingConfigurationImportSession)
    {
    }

    #[Route('/admin/configuration/import/cancel', name: 'admin_configuration_import_cancel', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('cancel-configuration-import', $submittedToken)) {
            $this->addFlash('error', ExpiredFormMessage::TEXT);

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Import);
        $this->addFlash('success', "L'import a été annulé : la configuration n'a pas changé.");

        return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
    }
}
