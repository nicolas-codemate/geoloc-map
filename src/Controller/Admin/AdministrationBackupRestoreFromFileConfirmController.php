<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationReplacementStatus;
use App\Enum\PendingConfigurationPurpose;
use App\Form\ExpiredFormMessage;
use App\Service\ConfigurationReplacer;
use App\Service\PendingConfigurationImportSession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreFromFileConfirmController extends AbstractController
{
    use DiscardsPendingConfigurationTrait;
    use RestoresConfigurationTrait;

    private const string PREVIEW_ROUTE_NAME = 'admin_backup_restore_from_file_preview';

    public function __construct(
        private readonly ConfigurationReplacer $configurationReplacer,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/backups/restore-from-file/confirm', name: 'admin_backup_restore_from_file_confirm', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('confirm-file-restore', $payload->getString('_token'))) {
            return $this->redirectWithRestoreError(
                ExpiredFormMessage::TEXT,
                self::PREVIEW_ROUTE_NAME,
                $this->keepOfferToRestoreWithoutPriorBackup($request),
            );
        }

        $pendingRestore = $this->pendingConfigurationImportSession->findReadable(PendingConfigurationPurpose::Restore);
        if (null === $pendingRestore) {
            return $this->discardMissingPendingConfigurationAndRedirect(PendingConfigurationPurpose::Restore);
        }

        if ($payload->getString('pendingRestoreId') !== $pendingRestore->id) {
            return $this->redirectWithRestoreError('Un autre fichier a été déposé depuis cet aperçu : vérifiez le nouvel aperçu.', self::PREVIEW_ROUTE_NAME);
        }

        $restoreOutcome = $this->configurationReplacer->restore(
            $pendingRestore->fileContents,
            $payload->getBoolean('allowRestoreWithoutPriorBackup'),
            $pendingRestore->configurationFingerprint,
        );

        if ($this->endsThePendingRestore($restoreOutcome->status)) {
            $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Restore);
        }

        return $this->respondToConfigurationRestoreOutcome(
            $restoreOutcome,
            sprintf(
                'Le fichier de sauvegarde a été restauré : %d %s.',
                count($restoreOutcome->analysis->normalizedMapConfigurations),
                count($restoreOutcome->analysis->normalizedMapConfigurations) > 1 ? 'cartes' : 'carte',
            ),
            fn (): Response => $this->redirectWithRestoreError(self::REFUSED_PENDING_FILE_MESSAGE),
            self::PREVIEW_ROUTE_NAME,
            retryRouteName: self::PREVIEW_ROUTE_NAME,
            configurationChangedMessage: "La configuration a changé depuis le dépôt du fichier : rien n'a été remplacé. Déposez à nouveau le fichier.",
        );
    }

    private function endsThePendingRestore(ConfigurationReplacementStatus $restoreStatus): bool
    {
        return match ($restoreStatus) {
            ConfigurationReplacementStatus::Replaced,
            ConfigurationReplacementStatus::RefusedByValidation,
            ConfigurationReplacementStatus::ConfigurationChanged,
            ConfigurationReplacementStatus::StorageFailed => true,
            // The administrator tries again from the preview with the same file.
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration,
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => false,
        };
    }
}
