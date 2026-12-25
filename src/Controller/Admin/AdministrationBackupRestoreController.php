<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationReplacementStatus;
use App\Exception\UnreadableConfigurationBackupException;
use App\Form\ExpiredFormMessage;
use App\Model\ConfigurationBackup;
use App\Model\MapConfigurationImportPreview;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfigurationReplacer;
use App\Service\MapConfigurationImporter;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreController extends AbstractController
{
    use RedirectsWithFlashTrait;
    use RestoresConfigurationTrait;

    public function __construct(
        private readonly ConfigurationBackupStore $configurationBackupStore,
        private readonly ConfigurationReplacer $configurationReplacer,
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        '/admin/backups/{backupId}/restore',
        name: 'admin_backup_restore',
        requirements: ['backupId' => ConfigurationBackupStore::BACKUP_ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $backupId, Request $request): Response
    {
        $backup = $this->configurationBackupStore->find($backupId);
        if (null === $backup) {
            throw $this->createNotFoundException();
        }

        $timeZone = $this->clock->now()->getTimezone();

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->renderRestorePreview($backup, $timeZone);
        }

        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('restore-backup-' . $backup->id, $payload->getString('_token'))) {
            return $this->redirectToRestorePageWithError($backup, ExpiredFormMessage::TEXT);
        }

        // Read before the restore records its own backups, whose rotation may delete this file.
        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException $exception) {
            return $this->redirectWithFlash('error', $exception->failure->describeInFrench() . " La configuration n'a pas été modifiée.", 'admin_backups');
        }

        // An empty or missing fingerprint matches no configuration, so the restore is refused as changed since the preview.
        $restoreResult = $this->configurationReplacer->restore(
            $plainConfigurationJson,
            $payload->getBoolean('allowRestoreWithoutPriorBackup'),
            $payload->getString('configurationFingerprint'),
        );

        // Every answer is a redirect: after a failed replacement the EntityManager is closed.
        return match ($restoreResult->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulRestore($restoreResult, sprintf(
                'La sauvegarde du %s a été restaurée : %s.',
                $backup->formatCreatedAt($timeZone),
                $restoreResult->analysisResult->describeMapCountInFrench(),
            )),
            // The restore page lists the errors.
            ConfigurationReplacementStatus::RefusedByValidation => $this->redirectToRestorePageWithError($backup, "La restauration a été refusée : la configuration n'a pas été modifiée."),
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration => $this->redirectToRestorePageWithError($backup, $this->describeRefusedRestoreOfUnreadableCurrentConfiguration($restoreResult)),
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => $this->redirectWithFlash('error', self::BEFORE_RESTORE_BACKUP_FAILED_MESSAGE, 'admin_backups'),
            ConfigurationReplacementStatus::ConfigurationChanged => $this->redirectWithFlash('error', "La configuration a changé depuis l'aperçu : rien n'a été remplacé. Recommencez pour voir le nouvel aperçu.", 'admin_backups'),
            ConfigurationReplacementStatus::StorageFailed => $this->redirectWithFlash('error', self::RESTORE_FAILED_MESSAGE, 'admin_backups'),
        };
    }

    private function redirectToRestorePageWithError(ConfigurationBackup $backup, string $errorMessage): Response
    {
        return $this->redirectWithFlash('error', $errorMessage, 'admin_backup_restore', ['backupId' => $backup->id]);
    }

    private function renderRestorePreview(ConfigurationBackup $backup, DateTimeZone $timeZone): Response
    {
        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException $exception) {
            return $this->renderRestorePage($backup, $timeZone, refusedBackupErrors: [$exception->failure->describeInFrench()]);
        }

        $importAnalysisResult = $this->mapConfigurationImporter->analyseBackupContents($plainConfigurationJson);
        if ($importAnalysisResult->hasErrors()) {
            return $this->renderRestorePage($backup, $timeZone, refusedBackupErrors: $importAnalysisResult->errors);
        }

        return $this->renderRestorePage(
            $backup,
            $timeZone,
            restorePreview: $this->mapConfigurationImporter->buildPreview($importAnalysisResult),
            restoreWarnings: $importAnalysisResult->warnings,
        );
    }

    /**
     * Without a preview, the page shows the errors and no restore form.
     *
     * @param list<string> $restoreWarnings
     * @param list<string> $refusedBackupErrors
     */
    private function renderRestorePage(
        ConfigurationBackup $backup,
        DateTimeZone $timeZone,
        ?MapConfigurationImportPreview $restorePreview = null,
        array $restoreWarnings = [],
        array $refusedBackupErrors = [],
    ): Response {
        $restoreHiddenFields = null === $restorePreview ? [] : ['configurationFingerprint' => $restorePreview->configurationFingerprint];

        return $this->render('admin/backup/restore.html.twig', [
            'restoreHeading' => sprintf('Restaurer la sauvegarde du %s ?', $backup->formatCreatedAt($timeZone)),
            'restoreSource' => 'de la sauvegarde',
            'restoredMapCount' => $backup->mapCount,
            'restorePreview' => $restorePreview,
            'restoreWarnings' => $restoreWarnings,
            'refusedBackupErrors' => $refusedBackupErrors,
            'restoreFormAction' => $this->generateUrl('admin_backup_restore', ['backupId' => $backup->id]),
            'restoreTokenId' => 'restore-backup-' . $backup->id,
            'restoreHiddenFields' => $restoreHiddenFields,
            'restoreCancelForm' => null,
        ]);
    }
}
