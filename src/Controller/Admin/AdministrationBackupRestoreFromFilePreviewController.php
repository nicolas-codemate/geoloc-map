<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreFromFilePreviewController extends AbstractController
{
    use DiscardsPendingConfigurationTrait;

    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
    ) {
    }

    #[Route('/admin/backups/restore-from-file/preview', name: 'admin_backup_restore_from_file_preview', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $pendingRestore = $this->pendingConfigurationImportSession->findReadable(PendingConfigurationPurpose::Restore);
        if (null === $pendingRestore) {
            return $this->discardMissingPendingConfigurationAndRedirect(PendingConfigurationPurpose::Restore);
        }

        $importAnalysisResult = $this->mapConfigurationImporter->analyseBackupContents($pendingRestore->fileContents);
        if ($importAnalysisResult->hasErrors()) {
            return $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Restore, self::REFUSED_PENDING_FILE_MESSAGE);
        }

        $restorePreview = $this->mapConfigurationImporter->buildPreview($importAnalysisResult);

        // The confirmation is checked against the stored configuration of the upload, so the preview must show that one.
        if ($restorePreview->configurationFingerprint !== $pendingRestore->configurationFingerprint) {
            return $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Restore, 'La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.');
        }

        return $this->render('admin/backup/restore.html.twig', [
            'restoreHeading' => 'Restaurer le fichier de sauvegarde ?',
            'restoreSource' => 'du fichier',
            'restoredMapCount' => count($importAnalysisResult->normalizedMapConfigurations),
            'restorePreview' => $restorePreview,
            'restoreWarnings' => $importAnalysisResult->warnings,
            'refusedBackupErrors' => [],
            'restoreFormAction' => $this->generateUrl('admin_backup_restore_from_file_confirm'),
            'restoreTokenId' => 'confirm-file-restore',
            'restoreHiddenFields' => ['pendingRestoreId' => $pendingRestore->id],
            'restoreCancelForm' => [
                'action' => $this->generateUrl('admin_backup_restore_from_file_cancel'),
                'tokenId' => 'cancel-file-restore',
            ],
        ]);
    }
}
