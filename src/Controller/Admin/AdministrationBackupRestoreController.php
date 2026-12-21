<?php

declare(strict_types=1);

namespace App\Controller\Admin;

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
    use RestoresConfigurationTrait;

    private const string UNDECRYPTABLE_BACKUP_MESSAGE = 'La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance.';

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
        priority: 1,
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

        $restorePageUrl = $this->generateRestorePageUrl($backup);

        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('restore-backup-' . $backup->id, $payload->getString('_token'))) {
            return $this->redirectWithRestoreError(ExpiredFormMessage::TEXT, $restorePageUrl);
        }

        // Read before the restore records its own backups, whose rotation may delete this file.
        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException) {
            return $this->redirectWithRestoreError(self::UNDECRYPTABLE_BACKUP_MESSAGE . " La configuration n'a pas été modifiée.");
        }

        // An empty or missing fingerprint matches no configuration, so the restore is refused as changed since the preview.
        $restoreResult = $this->configurationReplacer->restore(
            $plainConfigurationJson,
            $payload->getBoolean('allowRestoreWithoutPriorBackup'),
            $payload->getString('configurationFingerprint'),
        );

        return $this->respondToConfigurationRestoreResult(
            $restoreResult,
            sprintf(
                'La sauvegarde du %s a été restaurée : %d %s.',
                $backup->formatCreatedAt($timeZone),
                count($restoreResult->analysisResult->normalizedMapConfigurations),
                count($restoreResult->analysisResult->normalizedMapConfigurations) > 1 ? 'cartes' : 'carte',
            ),
            fn (): Response => $this->renderRestorePage(
                $backup,
                $timeZone,
                refusedBackupErrors: $restoreResult->analysisResult->errors,
                response: new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY),
            ),
            $restorePageUrl,
        );
    }

    private function renderRestorePreview(ConfigurationBackup $backup, DateTimeZone $timeZone): Response
    {
        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException) {
            return $this->renderRestorePage($backup, $timeZone, refusedBackupErrors: [self::UNDECRYPTABLE_BACKUP_MESSAGE]);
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
        ?Response $response = null,
    ): Response {
        $restoreHiddenFields = null === $restorePreview ? [] : ['configurationFingerprint' => $restorePreview->configurationFingerprint];

        return $this->render('admin/backup/restore.html.twig', [
            'restoreHeading' => sprintf('Restaurer la sauvegarde du %s ?', $backup->formatCreatedAt($timeZone)),
            'restoreSource' => 'de la sauvegarde',
            'restoredMapCount' => $backup->mapCount,
            'restorePreview' => $restorePreview,
            'restoreWarnings' => $restoreWarnings,
            'refusedBackupErrors' => $refusedBackupErrors,
            'restoreFormAction' => $this->generateRestorePageUrl($backup),
            'restoreTokenId' => 'restore-backup-' . $backup->id,
            'restoreHiddenFields' => $restoreHiddenFields,
            'restoreCancelForm' => null,
        ], $response);
    }

    private function generateRestorePageUrl(ConfigurationBackup $backup): string
    {
        return $this->generateUrl('admin_backup_restore', ['backupId' => $backup->id]);
    }
}
