<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\UnreadableConfigurationBackupException;
use App\Form\ExpiredFormMessage;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupRestorer;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationImporter;
use App\Service\MapConfigurationImportPreview;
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
        private readonly ConfigurationBackupRestorer $configurationBackupRestorer,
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
            return $this->renderRestorePreview($backup, $timeZone, $request);
        }

        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('restore-backup-' . $backup->id, $payload->getString('_token'))) {
            return $this->redirectWithRestoreError(
                ExpiredFormMessage::TEXT,
                'admin_backup_restore',
                $this->buildRestorePageRouteParameters($backup, $request),
            );
        }

        // Read before the restore records its own backups, whose rotation may delete this file.
        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException) {
            return $this->redirectWithRestoreError(self::UNDECRYPTABLE_BACKUP_MESSAGE . " La configuration n'a pas été modifiée.");
        }

        $previewConfigurationFingerprint = $payload->getString('configurationFingerprint');
        $restoreOutcome = $this->configurationBackupRestorer->restore(
            $plainConfigurationJson,
            $payload->getBoolean('allowRestoreWithoutPriorBackup'),
            '' === $previewConfigurationFingerprint ? null : $previewConfigurationFingerprint,
        );

        return $this->respondToConfigurationRestoreOutcome(
            $restoreOutcome,
            sprintf(
                'La sauvegarde du %s a été restaurée : %d carte(s).',
                $backup->formatCreatedAt($timeZone),
                count($restoreOutcome->analysis->normalizedMapConfigurations),
            ),
            fn (): Response => $this->renderRestorePage(
                $backup,
                $timeZone,
                $request,
                refusedBackupErrors: $restoreOutcome->analysis->errors,
                response: new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY),
            ),
            'admin_backup_restore',
            ['backupId' => $backup->id],
        );
    }

    private function renderRestorePreview(ConfigurationBackup $backup, DateTimeZone $timeZone, Request $request): Response
    {
        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException) {
            return $this->renderRestorePage($backup, $timeZone, $request, refusedBackupErrors: [self::UNDECRYPTABLE_BACKUP_MESSAGE]);
        }

        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($plainConfigurationJson);
        if ($importAnalysis->hasErrors()) {
            return $this->renderRestorePage($backup, $timeZone, $request, refusedBackupErrors: $importAnalysis->errors);
        }

        return $this->renderRestorePage(
            $backup,
            $timeZone,
            $request,
            restorePreview: $this->mapConfigurationImporter->buildPreview($importAnalysis),
            restoreWarnings: $importAnalysis->warnings,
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
        Request $request,
        ?MapConfigurationImportPreview $restorePreview = null,
        array $restoreWarnings = [],
        array $refusedBackupErrors = [],
        ?Response $response = null,
    ): Response {
        $restoreHiddenFields = null === $restorePreview ? [] : ['configurationFingerprint' => $restorePreview->configurationFingerprint];

        return $this->render('admin/backup/restore.html.twig', [
            'restoreHeading' => sprintf('Restaurer la sauvegarde du %s ?', $backup->formatCreatedAt($timeZone)),
            'restoreIntroduction' => sprintf(
                "Toute la configuration actuelle sera remplacée par celle de la sauvegarde (%d carte(s)). La configuration actuelle est d'abord sauvegardée (« Avant restauration ») quand elle contient des cartes ; si elle ne peut pas l'être, la restauration est refusée.",
                $backup->mapCount,
            ),
            'restorePreview' => $restorePreview,
            'restoreWarnings' => $restoreWarnings,
            'refusedBackupErrors' => $refusedBackupErrors,
            'restoreFormAction' => $this->generateUrl('admin_backup_restore', $this->buildRestorePageRouteParameters($backup, $request)),
            'restoreTokenId' => 'restore-backup-' . $backup->id,
            'restoreHiddenFields' => $restoreHiddenFields,
            'offersRestoreWithoutPriorBackup' => $this->offersRestoreWithoutPriorBackup($request),
        ], $response);
    }

    /**
     * @return array<string, string>
     */
    private function buildRestorePageRouteParameters(ConfigurationBackup $backup, Request $request): array
    {
        $restorePageRouteParameters = ['backupId' => $backup->id];
        if ($this->offersRestoreWithoutPriorBackup($request)) {
            $restorePageRouteParameters[self::OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER] = '1';
        }

        return $restorePageRouteParameters;
    }
}
