<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreFromFilePreviewController extends AbstractController
{
    use DiscardsPendingConfigurationRestoreTrait;
    use OffersRestoreWithoutPriorBackupTrait;

    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
    ) {
    }

    #[Route('/admin/backups/restore-from-file/preview', name: 'admin_backup_restore_from_file_preview', methods: ['GET'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $pendingRestore = $this->pendingConfigurationImportSession->findReadable(PendingConfigurationPurpose::Restore);
        if (null === $pendingRestore) {
            return $this->discardPendingRestoreAndRedirect(self::NO_PENDING_RESTORE_MESSAGE);
        }

        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($pendingRestore->fileContents);
        if ($importAnalysis->hasErrors()) {
            return $this->discardPendingRestoreAndRedirect(self::REFUSED_PENDING_RESTORE_MESSAGE);
        }

        $restorePreview = $this->mapConfigurationImporter->buildPreview($importAnalysis);

        // The confirmation is checked against the stored configuration of the upload, so the preview must show that one.
        if ($restorePreview->configurationFingerprint !== $pendingRestore->configurationFingerprint) {
            return $this->discardPendingRestoreAndRedirect('La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.');
        }

        return $this->render('admin/backup/restore.html.twig', [
            'restoreHeading' => 'Restaurer le fichier de sauvegarde ?',
            'restoreIntroduction' => sprintf(
                "Toute la configuration actuelle sera remplacée par celle du fichier (%d carte(s)). La configuration actuelle est d'abord sauvegardée (« Avant restauration ») quand elle contient des cartes ; si elle ne peut pas l'être, la restauration est refusée.",
                count($importAnalysis->normalizedMapConfigurations),
            ),
            'restorePreview' => $restorePreview,
            'restoreWarnings' => $importAnalysis->warnings,
            'refusedBackupErrors' => [],
            'restoreFormAction' => $this->generateUrl('admin_backup_restore_from_file_confirm', $this->keepOfferToRestoreWithoutPriorBackup($request)),
            'restoreTokenId' => 'confirm-file-restore',
            'restoreHiddenFields' => ['pendingRestoreId' => $pendingRestore->id],
            'restoreCancelForm' => [
                'action' => $this->generateUrl('admin_backup_restore_from_file_cancel'),
                'tokenId' => 'cancel-file-restore',
            ],
            'offersRestoreWithoutPriorBackup' => $this->offersRestoreWithoutPriorBackup($request),
        ]);
    }
}
