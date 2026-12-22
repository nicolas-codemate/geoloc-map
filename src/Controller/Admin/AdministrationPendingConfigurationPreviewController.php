<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Model\MapConfigurationImportAnalysisResult;
use App\Model\MapConfigurationImportPreview;
use App\Model\PendingConfigurationImport;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationPendingConfigurationPreviewController extends AbstractController
{
    use DiscardsPendingConfigurationTrait;

    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
    ) {
    }

    #[Route(
        '/admin/configuration/import/preview',
        name: 'admin_configuration_import_preview',
        defaults: ['purpose' => PendingConfigurationPurpose::Import->value],
        methods: ['GET'],
        priority: 1,
    )]
    #[Route(
        '/admin/backups/restore-from-file/preview',
        name: 'admin_backup_restore_from_file_preview',
        defaults: ['purpose' => PendingConfigurationPurpose::Restore->value],
        methods: ['GET'],
        priority: 1,
    )]
    public function __invoke(PendingConfigurationPurpose $purpose): Response
    {
        $pendingConfiguration = $this->pendingConfigurationImportSession->findReadable($purpose);
        if (null === $pendingConfiguration) {
            return $this->discardMissingPendingConfigurationAndRedirect($purpose);
        }

        $importAnalysisResult = match ($purpose) {
            PendingConfigurationPurpose::Import => $this->mapConfigurationImporter->analyseFileContents($pendingConfiguration->fileContents),
            PendingConfigurationPurpose::Restore => $this->mapConfigurationImporter->analyseBackupContents($pendingConfiguration->fileContents),
        };
        if ($importAnalysisResult->hasErrors()) {
            return $this->discardPendingConfigurationAndRedirect($purpose, self::REFUSED_PENDING_FILE_MESSAGE);
        }

        $preview = $this->mapConfigurationImporter->buildPreview($importAnalysisResult);

        // The confirmation is checked against the stored configuration of the upload, so the preview must show that one.
        if ($preview->configurationFingerprint !== $pendingConfiguration->configurationFingerprint) {
            return $this->discardPendingConfigurationAndRedirect($purpose, 'La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.');
        }

        return match ($purpose) {
            PendingConfigurationPurpose::Import => $this->renderImportPreview($pendingConfiguration, $importAnalysisResult, $preview),
            PendingConfigurationPurpose::Restore => $this->renderRestorePreview($pendingConfiguration, $importAnalysisResult, $preview),
        };
    }

    private function renderImportPreview(
        PendingConfigurationImport $pendingImport,
        MapConfigurationImportAnalysisResult $importAnalysisResult,
        MapConfigurationImportPreview $importPreview,
    ): Response {
        return $this->render('admin/configuration/preview.html.twig', [
            'importedMapCount' => count($importAnalysisResult->normalizedMapConfigurations),
            'importWarnings' => $importAnalysisResult->warnings,
            'importPreview' => $importPreview,
            'pendingConfigurationId' => $pendingImport->id,
            'confirmationTokenId' => PendingConfigurationPurpose::Import->getConfirmationTokenId(),
            'cancellationTokenId' => PendingConfigurationPurpose::Import->getCancellationTokenId(),
        ]);
    }

    private function renderRestorePreview(
        PendingConfigurationImport $pendingRestore,
        MapConfigurationImportAnalysisResult $importAnalysisResult,
        MapConfigurationImportPreview $restorePreview,
    ): Response {
        return $this->render('admin/backup/restore.html.twig', [
            'restoreHeading' => 'Restaurer le fichier de sauvegarde ?',
            'restoreSource' => 'du fichier',
            'restoredMapCount' => count($importAnalysisResult->normalizedMapConfigurations),
            'restorePreview' => $restorePreview,
            'restoreWarnings' => $importAnalysisResult->warnings,
            'refusedBackupErrors' => [],
            'restoreFormAction' => $this->generateUrl('admin_backup_restore_from_file_confirm'),
            'restoreTokenId' => PendingConfigurationPurpose::Restore->getConfirmationTokenId(),
            'restoreHiddenFields' => ['pendingConfigurationId' => $pendingRestore->id],
            'restoreCancelForm' => [
                'action' => $this->generateUrl('admin_backup_restore_from_file_cancel'),
                'tokenId' => PendingConfigurationPurpose::Restore->getCancellationTokenId(),
            ],
        ]);
    }
}
