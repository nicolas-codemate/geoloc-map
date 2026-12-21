<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Form\ConfigurationBackupRestoreType;
use App\Repository\MapDefinitionRepository;
use App\Service\FileEncrypter;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupRestoreFromFileController extends AbstractController
{
    public function __construct(
        private readonly FileEncrypter $fileEncrypter,
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly BackupListPageVariables $backupListPageVariables,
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

        $uploadedContents = $uploadedFile->getContent();

        try {
            $plainConfigurationJson = $this->fileEncrypter->decryptContents($uploadedContents);
        } catch (KeyManagementExceptionInterface) {
            if ($this->fileEncrypter->looksEncrypted($uploadedContents)) {
                $restoreForm->get('backupFile')->addError(new FormError(
                    "Le fichier ne peut pas être déchiffré : il est altéré, n'est pas une sauvegarde de cette application, ou a été chiffré avec une autre clé que celle de cette instance (GEOLOC_ENCRYPTION_KEY).",
                ));

                return $this->renderBackupList($restoreForm);
            }

            // A downloaded backup holds the configuration in plain JSON.
            $plainConfigurationJson = $uploadedContents;
        }

        $importAnalysisResult = $this->mapConfigurationImporter->analyseBackupContents($plainConfigurationJson);
        if ($importAnalysisResult->hasErrors()) {
            foreach ($importAnalysisResult->errors as $refusedFileError) {
                $restoreForm->get('backupFile')->addError(new FormError($refusedFileError));
            }

            return $this->renderBackupList($restoreForm);
        }

        // Until the confirmation, the decrypted configuration waits encrypted in the pending store, never in the session.
        $this->pendingConfigurationImportSession->start(
            PendingConfigurationPurpose::Restore,
            $plainConfigurationJson,
            $this->mapDefinitionRepository->computeConfigurationFingerprint(),
        );

        return $this->redirectToRoute('admin_backup_restore_from_file_preview', [], Response::HTTP_SEE_OTHER);
    }

    private function renderBackupList(FormInterface $restoreForm): Response
    {
        return $this->render(
            'admin/backup/index.html.twig',
            $this->backupListPageVariables->build($restoreForm),
            new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY),
        );
    }
}
