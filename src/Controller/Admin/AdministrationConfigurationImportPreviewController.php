<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationImportPreviewController extends AbstractController
{
    use DiscardsPendingConfigurationImportTrait;

    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
    ) {
    }

    #[Route('/admin/configuration/import/preview', name: 'admin_configuration_import_preview', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $pendingImport = $this->pendingConfigurationImportSession->findReadable(PendingConfigurationPurpose::Import);
        if (null === $pendingImport) {
            return $this->discardPendingImportAndRedirect(self::NO_PENDING_IMPORT_MESSAGE);
        }

        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($pendingImport->fileContents);
        if ($importAnalysis->hasErrors()) {
            return $this->discardPendingImportAndRedirect(self::REFUSED_PENDING_IMPORT_MESSAGE);
        }

        $importPreview = $this->mapConfigurationImporter->buildPreview($importAnalysis);

        // The confirmation is checked against the stored configuration of the upload, so the preview must show that one.
        if ($importPreview->configurationFingerprint !== $pendingImport->configurationFingerprint) {
            return $this->discardPendingImportAndRedirect('La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.');
        }

        return $this->render('admin/configuration/preview.html.twig', [
            'importedMapCount' => count($importAnalysis->normalizedMapConfigurations),
            'importWarnings' => $importAnalysis->warnings,
            'importPreview' => $importPreview,
            'pendingImportId' => $pendingImport->id,
        ]);
    }
}
