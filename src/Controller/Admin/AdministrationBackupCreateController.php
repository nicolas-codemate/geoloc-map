<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupRecording;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupCreateController extends AbstractController
{
    public function __construct(
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/backups/create', name: 'admin_backup_create', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('create-backup', $submittedToken)) {
            $this->addFlash('error', 'La sauvegarde a été refusée : le formulaire a expiré. Recommencez.');

            return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
        }

        $recording = $this->configurationBackupRecorder->record(ConfigurationBackupReason::Manual);

        [$flashType, $flashMessage] = match ($recording->status) {
            ConfigurationBackupRecordingStatus::Created => [
                'success',
                sprintf('Sauvegarde créée : %s.', $this->formatBackupCreatedAt($recording)),
            ],
            ConfigurationBackupRecordingStatus::IdenticalToNewest => [
                'info',
                sprintf('La configuration est identique à la sauvegarde du %s : aucun fichier créé.', $this->formatBackupCreatedAt($recording)),
            ],
            ConfigurationBackupRecordingStatus::EmptyConfiguration => [
                'info',
                'La configuration ne contient aucune carte : aucun fichier créé.',
            ],
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => [
                'error',
                sprintf(
                    'La sauvegarde a été refusée : des objets ne peuvent pas être déchiffrés. Objets concernés : %s.',
                    implode(' ; ', $recording->unreadableObjectLabels),
                ),
            ],
            ConfigurationBackupRecordingStatus::Failed => [
                'error',
                "La sauvegarde a échoué : l'erreur est journalisée.",
            ],
        };
        $this->addFlash($flashType, $flashMessage);

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }

    private function formatBackupCreatedAt(ConfigurationBackupRecording $recording): string
    {
        $backup = $recording->backup ?? throw new LogicException('A created or identical backup recording always holds its backup.');

        return $backup->formatCreatedAt($this->clock->now()->getTimezone());
    }
}
