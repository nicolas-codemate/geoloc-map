<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use App\Service\PendingConfigurationImportStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationImportPreviewController extends AbstractController
{
    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly PendingConfigurationImportStore $pendingConfigurationImportStore,
    ) {
    }

    #[Route('/admin/configuration/import/preview', name: 'admin_configuration_import_preview', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $pendingImport = $this->pendingConfigurationImportSession->find();
        $pendingFileContents = null === $pendingImport ? null : $this->pendingConfigurationImportStore->read($pendingImport['id']);
        if (null === $pendingImport || null === $pendingFileContents) {
            return $this->discardPendingImportAndRedirect('Aucun import en attente : déposez à nouveau le fichier.');
        }

        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($pendingFileContents);
        if ($importAnalysis->hasErrors() || null === $importAnalysis->preview) {
            return $this->discardPendingImportAndRedirect('Le fichier en attente a été refusé : déposez-le à nouveau pour voir les erreurs.');
        }

        // The confirmation is checked against the stored configuration of the upload, so the preview must show that one.
        if ($importAnalysis->configurationFingerprint !== $pendingImport['fingerprint']) {
            return $this->discardPendingImportAndRedirect('La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.');
        }

        return $this->render('admin/configuration/preview.html.twig', [
            'importAnalysis' => $importAnalysis,
            'importPreview' => $importAnalysis->preview,
            'pendingImportId' => $pendingImport['id'],
        ]);
    }

    private function discardPendingImportAndRedirect(string $errorMessage): Response
    {
        $this->pendingConfigurationImportSession->discard();
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
    }
}
