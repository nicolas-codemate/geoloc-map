<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationReplacementStatus;
use App\Enum\PendingConfigurationPurpose;
use App\Model\ConfigurationReplacementResult;
use App\Model\PendingConfigurationImport;
use App\Service\ConfigurationReplacer;
use App\Service\PendingConfigurationImportSession;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationPendingConfigurationConfirmController extends AbstractController
{
    use DiscardsPendingConfigurationTrait;
    use RedirectsExpiredFormTrait;
    use RestoresConfigurationTrait;

    private const string CONFIGURATION_CHANGED_SINCE_PREVIEW_MESSAGE = "La configuration a changé depuis l'aperçu : déposez à nouveau le fichier.";

    public function __construct(
        private readonly ConfigurationReplacer $configurationReplacer,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        '/admin/configuration/import/confirm',
        name: 'admin_configuration_import_confirm',
        defaults: ['purpose' => PendingConfigurationPurpose::Import->value],
        methods: ['POST'],
        priority: 1,
    )]
    #[Route(
        '/admin/backups/restore-from-file/confirm',
        name: 'admin_backup_restore_from_file_confirm',
        defaults: ['purpose' => PendingConfigurationPurpose::Restore->value],
        methods: ['POST'],
        priority: 1,
    )]
    public function __invoke(Request $request, PendingConfigurationPurpose $purpose): Response
    {
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid($purpose->getConfirmationTokenId(), $payload->getString('_token'))) {
            return $this->redirectToRouteWithExpiredFormMessage($purpose->getPreviewRouteName());
        }

        $pendingConfiguration = $this->pendingConfigurationImportSession->findReadable($purpose);
        if (null === $pendingConfiguration) {
            return $this->discardMissingPendingConfigurationAndRedirect($purpose);
        }

        if ($payload->getString('pendingConfigurationId') !== $pendingConfiguration->id) {
            return $this->redirectToPreviewWithError($purpose, 'Un autre fichier a été déposé depuis cet aperçu : vérifiez le nouvel aperçu.');
        }

        return match ($purpose) {
            PendingConfigurationPurpose::Import => $this->importPendingFile($pendingConfiguration),
            PendingConfigurationPurpose::Restore => $this->restorePendingFile($pendingConfiguration, $payload->getBoolean('allowRestoreWithoutPriorBackup')),
        };
    }

    private function importPendingFile(PendingConfigurationImport $pendingImport): Response
    {
        $replacementResult = $this->configurationReplacer->import($pendingImport->fileContents, $pendingImport->configurationFingerprint);

        return match ($replacementResult->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulImport($replacementResult),
            ConfigurationReplacementStatus::RefusedByValidation => $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import, self::REFUSED_PENDING_FILE_MESSAGE),
            ConfigurationReplacementStatus::ConfigurationChanged => $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import, self::CONFIGURATION_CHANGED_SINCE_PREVIEW_MESSAGE),
            ConfigurationReplacementStatus::StorageFailed => $this->redirectToPreviewWithError(PendingConfigurationPurpose::Import, "L'import a échoué : aucune modification n'a été enregistrée."),
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration,
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => throw new LogicException('An import is never refused because of its before-import backup.'),
        };
    }

    private function redirectAfterSuccessfulImport(ConfigurationReplacementResult $replacementResult): Response
    {
        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Import);

        return $this->redirectAfterSuccessfulReplacement(
            $replacementResult,
            sprintf('La configuration importée a remplacé la configuration précédente : %s.', $replacementResult->analysisResult->describeMapCountInFrench()),
            'admin_map_list',
        );
    }

    private function restorePendingFile(PendingConfigurationImport $pendingRestore, bool $allowRestoreWithoutPriorBackup): Response
    {
        $restoreResult = $this->configurationReplacer->restore(
            $pendingRestore->fileContents,
            $allowRestoreWithoutPriorBackup,
            $pendingRestore->configurationFingerprint,
        );

        return match ($restoreResult->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulFileRestore($restoreResult),
            ConfigurationReplacementStatus::RefusedByValidation => $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Restore, self::REFUSED_PENDING_FILE_MESSAGE),
            ConfigurationReplacementStatus::ConfigurationChanged => $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Restore, "La configuration a changé depuis le dépôt du fichier : rien n'a été remplacé. Déposez à nouveau le fichier."),
            ConfigurationReplacementStatus::StorageFailed => $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Restore, self::RESTORE_FAILED_MESSAGE),
            // The administrator tries again from the preview with the same file.
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration => $this->redirectToPreviewWithError(PendingConfigurationPurpose::Restore, $this->describeRefusedRestoreOfUnreadableCurrentConfiguration($restoreResult)),
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => $this->redirectToPreviewWithError(PendingConfigurationPurpose::Restore, self::BEFORE_RESTORE_BACKUP_FAILED_MESSAGE),
        };
    }

    private function redirectAfterSuccessfulFileRestore(ConfigurationReplacementResult $restoreResult): Response
    {
        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Restore);

        return $this->redirectAfterSuccessfulRestore(
            $restoreResult,
            sprintf('Le fichier de sauvegarde a été restauré : %s.', $restoreResult->analysisResult->describeMapCountInFrench()),
        );
    }

    private function redirectToPreviewWithError(PendingConfigurationPurpose $purpose, string $errorMessage): Response
    {
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute($purpose->getPreviewRouteName(), [], Response::HTTP_SEE_OTHER);
    }
}
