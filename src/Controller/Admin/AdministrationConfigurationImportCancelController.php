<?php

declare(strict_types=1);

namespace App\Controller\Admin;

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
            $this->addFlash('error', "L'annulation a été refusée : le formulaire a expiré. Recommencez.");

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $this->pendingConfigurationImportSession->discard();
        $this->addFlash('success', "L'import a été annulé : la configuration n'a pas changé.");

        return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
    }
}
