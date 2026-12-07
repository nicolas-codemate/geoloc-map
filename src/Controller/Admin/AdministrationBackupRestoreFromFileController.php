<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ConfigurationBackupRestoreType;
use App\Service\BackupDestinationOverviewProvider;
use App\Service\ConfigurationBackupRestorer;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\ScheduledConfigurationBackupRunStore;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreFromFileController extends AbstractController
{
    use RestoresConfigurationTrait;

    public function __construct(
        private readonly FileEncrypter $fileEncrypter,
        private readonly ConfigurationBackupRestorer $configurationBackupRestorer,
        private readonly ConfigurationBackupStore $configurationBackupStore,
        private readonly ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
        private readonly ScheduledConfigurationBackupRunStore $scheduledConfigurationBackupRunStore,
        private readonly BackupDestinationOverviewProvider $backupDestinationOverviewProvider,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/backups/restore-from-file', name: 'admin_backup_restore_from_file', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $restoreForm = $this->createForm(ConfigurationBackupRestoreType::class, null, [
            'action' => $this->generateUrl('admin_backup_restore_from_file'),
        ]);
        $restoreForm->handleRequest($request);

        if (!$restoreForm->isSubmitted()) {
            return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
        }

        if (!$restoreForm->isValid()) {
            return $this->renderBackupList($restoreForm);
        }

        $uploadedFile = $restoreForm->get('backupFile')->getData();
        if (!$uploadedFile instanceof File) {
            throw new LogicException('A valid backup restore form always holds a file.');
        }

        // The decrypted configuration stays in memory: it is never written to disk nor put in the session.
        try {
            $plainConfigurationJson = $this->fileEncrypter->decryptContents($uploadedFile->getContent());
        } catch (KeyManagementExceptionInterface) {
            return $this->renderBackupList($restoreForm, [
                "Le fichier ne peut pas être déchiffré : il est altéré, n'est pas une sauvegarde de cette application, ou a été chiffré avec une autre clé que celle de cette instance (GEOLOC_ENCRYPTION_KEY).",
            ]);
        }

        $restoreOutcome = $this->configurationBackupRestorer->restore(
            $plainConfigurationJson,
            true === $restoreForm->get('allowRestoreWithoutPriorBackup')->getData(),
        );

        return $this->respondToConfigurationRestoreOutcome(
            $restoreOutcome,
            sprintf(
                'Le fichier de sauvegarde a été restauré : %d carte(s).',
                count($restoreOutcome->analysis->normalizedMapConfigurations),
            ),
            fn (): Response => $this->renderBackupList($restoreForm, $restoreOutcome->analysis->errors),
            'admin_backups',
        );
    }

    /**
     * @param list<string> $refusedFileErrors
     */
    private function renderBackupList(FormInterface $restoreForm, array $refusedFileErrors = []): Response
    {
        $now = $this->clock->now();

        return $this->render('admin/backup/index.html.twig', [
            'backups' => $this->configurationBackupStore->list(),
            'now' => $now,
            'timeZone' => $now->getTimezone(),
            'retentionCount' => $this->configurationBackupRetentionCount->resolve(),
            'lastScheduledBackupRun' => $this->scheduledConfigurationBackupRunStore->findLast(),
            'backupDestinationOverviews' => $this->backupDestinationOverviewProvider->listOverviews(),
            'restoreForm' => $restoreForm,
            'refusedFileErrors' => $refusedFileErrors,
        ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
