<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\UnreadableConfigurationBackupException;
use App\Form\ExpiredFormMessage;
use App\Service\ConfigurationBackupStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupDownloadController extends AbstractController
{
    use RedirectsWithFlashTrait;

    public function __construct(private readonly ConfigurationBackupStore $configurationBackupStore)
    {
    }

    #[Route(
        '/admin/backups/{backupId}/download',
        name: 'admin_backup_download',
        requirements: ['backupId' => ConfigurationBackupStore::BACKUP_ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $backupId, Request $request): Response
    {
        $backup = $this->configurationBackupStore->find($backupId);
        if (null === $backup) {
            throw $this->createNotFoundException();
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('download-backup-' . $backup->id, $submittedToken)) {
            return $this->redirectWithFlash('error', ExpiredFormMessage::TEXT, 'admin_backups');
        }

        try {
            $plainConfigurationJson = $this->configurationBackupStore->readDecryptedContents($backup->id);
        } catch (UnreadableConfigurationBackupException $exception) {
            return $this->redirectWithFlash('error', $exception->failure->describeInFrench(), 'admin_backups');
        }

        $contentDisposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('geoloc-map-backup-%s.json', $backup->id));

        return new Response($plainConfigurationJson, Response::HTTP_OK, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => $contentDisposition,
            'Cache-Control' => 'no-store',
        ]);
    }
}
