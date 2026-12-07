<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\UnreadableConfigurationBackupException;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupRestorer;
use App\Service\ConfigurationBackupStore;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreController extends AbstractController
{
    use RestoresConfigurationTrait;

    public function __construct(
        private readonly ConfigurationBackupStore $configurationBackupStore,
        private readonly ConfigurationBackupRestorer $configurationBackupRestorer,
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
            return $this->renderRestoreConfirmation($backup, $timeZone);
        }

        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('restore-backup-' . $backup->id, $payload->getString('_token'))) {
            return $this->redirectWithRestoreError(
                'La restauration a été refusée : le formulaire a expiré. Recommencez.',
                'admin_backup_restore',
                ['backupId' => $backup->id],
            );
        }

        // Read before the restore records its own backups, whose rotation may delete this file.
        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException) {
            return $this->redirectWithRestoreError(
                "La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance. La configuration n'a pas été modifiée.",
            );
        }

        $restoreOutcome = $this->configurationBackupRestorer->restore(
            $plainConfigurationJson,
            $payload->getBoolean('allowRestoreWithoutPriorBackup'),
        );

        return $this->respondToConfigurationRestoreOutcome(
            $restoreOutcome,
            sprintf(
                'La sauvegarde du %s a été restaurée : %d carte(s).',
                $backup->formatCreatedAt($timeZone),
                count($restoreOutcome->analysis->normalizedMapConfigurations),
            ),
            fn (): Response => $this->renderRestoreConfirmation(
                $backup,
                $timeZone,
                $restoreOutcome->analysis->errors,
                new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY),
            ),
            'admin_backup_restore',
            ['backupId' => $backup->id],
        );
    }

    /**
     * @param list<string> $refusedBackupErrors
     */
    private function renderRestoreConfirmation(
        ConfigurationBackup $backup,
        DateTimeZone $timeZone,
        array $refusedBackupErrors = [],
        ?Response $response = null,
    ): Response {
        return $this->render('admin/backup/restore.html.twig', [
            'backup' => $backup,
            'timeZone' => $timeZone,
            'refusedBackupErrors' => $refusedBackupErrors,
        ], $response);
    }
}
