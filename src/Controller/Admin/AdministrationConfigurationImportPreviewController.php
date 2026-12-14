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
    use DiscardsPendingConfigurationTrait;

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
            return $this->discardMissingPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import);
        }

        $importAnalysisResult = $this->mapConfigurationImporter->analyseFileContents($pendingImport->fileContents);
        if ($importAnalysisResult->hasErrors()) {
            return $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import, self::REFUSED_PENDING_FILE_MESSAGE);
        }

        $importPreview = $this->mapConfigurationImporter->buildPreview($importAnalysisResult);

        // The confirmation is checked against the stored configuration of the upload, so the preview must show that one.
        if ($importPreview->configurationFingerprint !== $pendingImport->configurationFingerprint) {
            return $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import, 'La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.');
        }

        return $this->render('admin/configuration/preview.html.twig', [
            'importedMapCount' => count($importAnalysisResult->normalizedMapConfigurations),
            'importWarnings' => $importAnalysisResult->warnings,
            'importPreview' => $importPreview,
            'pendingImportId' => $pendingImport->id,
        ]);
    }
}
