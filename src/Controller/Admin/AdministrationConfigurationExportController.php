<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\UnreadableConfigurationExportException;
use App\Service\MapConfigurationExporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationExportController extends AbstractController
{
    public function __construct(private readonly MapConfigurationExporter $mapConfigurationExporter)
    {
    }

    #[Route('/admin/configuration/export', name: 'admin_configuration_export', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('export-configuration', $submittedToken)) {
            $this->addFlash('error', "L'export a été refusé : le formulaire a expiré. Recommencez.");

            return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
        }

        try {
            $exportedJson = $this->mapConfigurationExporter->exportAsJson();
        } catch (UnreadableConfigurationExportException $exception) {
            $this->addFlash('error', sprintf('%s Objets concernés : %s.', $exception->getMessage(), implode(' ; ', $exception->unreadableObjectLabels)));

            return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
        }

        $contentDisposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->mapConfigurationExporter->buildExportFileName());

        return new Response($exportedJson, Response::HTTP_OK, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => $contentDisposition,
            'Cache-Control' => 'no-store',
        ]);
    }
}
