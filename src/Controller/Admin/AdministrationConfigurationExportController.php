<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\UnreadableConfigurationExportException;
use App\Form\ExpiredFormMessage;
use App\Model\StoredMapPivot;
use App\Service\MapConfigurationExporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationExportController extends AbstractController
{
    use RedirectsWithFlashTrait;

    public function __construct(private readonly MapConfigurationExporter $mapConfigurationExporter)
    {
    }

    #[Route('/admin/configuration/export', name: 'admin_configuration_export', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('export-configuration', $submittedToken)) {
            return $this->redirectWithFlash('error', ExpiredFormMessage::TEXT, 'admin_configuration');
        }

        try {
            $exportedJson = $this->mapConfigurationExporter->exportAsJson();
        } catch (UnreadableConfigurationExportException $exception) {
            return $this->redirectWithFlash(
                'error',
                sprintf('%s Objets concernés : %s.', $exception->getMessage(), StoredMapPivot::joinUnreadableObjectLabels($exception->unreadableObjectLabels)),
                'admin_configuration',
            );
        }

        $contentDisposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->mapConfigurationExporter->buildExportFileName());

        return new Response($exportedJson, Response::HTTP_OK, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => $contentDisposition,
            'Cache-Control' => 'no-store',
        ]);
    }
}
