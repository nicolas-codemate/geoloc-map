<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\UnreadableConfigurationBackupException;
use App\Service\ConfigurationBackupStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupDownloadController extends AbstractController
{
    public function __construct(private readonly ConfigurationBackupStore $configurationBackupStore)
    {
    }

    #[Route(
        '/admin/backups/{backupId}/download',
        name: 'admin_backup_download',
        requirements: ['backupId' => ConfigurationBackupStore::BACKUP_ID_REQUIREMENT],
        methods: ['POST'],
        priority: 1,
    )]
    public function __invoke(string $backupId, Request $request): Response
    {
        $backup = $this->configurationBackupStore->find($backupId);
        if (null === $backup) {
            throw $this->createNotFoundException();
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('download-backup-' . $backup->id, $submittedToken)) {
            $this->addFlash('error', 'Le téléchargement a été refusé : le formulaire a expiré. Recommencez.');

            return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
        }

        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException) {
            $this->addFlash('error', 'La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance.');

            return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
        }

        $contentDisposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('geoloc-map-backup-%s.json', $backup->id));

        return new Response($plainConfigurationJson, Response::HTTP_OK, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => $contentDisposition,
            'Cache-Control' => 'no-store',
        ]);
    }
}
