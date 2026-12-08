<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\ConfigurationBackupStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupDeleteController extends AbstractController
{
    public function __construct(
        private readonly ConfigurationBackupStore $configurationBackupStore,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        '/admin/backups/{backupId}/delete',
        name: 'admin_backup_delete',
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
            return $this->render('admin/backup/delete.html.twig', ['backup' => $backup, 'timeZone' => $timeZone]);
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('delete-backup-' . $backup->id, $submittedToken)) {
            $this->addFlash('error', 'La suppression a été refusée : le formulaire a expiré. Recommencez.');

            return $this->redirectToRoute('admin_backup_delete', ['backupId' => $backup->id], Response::HTTP_SEE_OTHER);
        }

        try {
            $deleted = $this->configurationBackupStore->delete($backup->id);
        } catch (LockConflictedException) {
            $this->addFlash('error', 'La suppression a échoué : une autre opération sur les sauvegardes est en cours. Réessayez dans un instant.');

            return $this->redirectToRoute('admin_backup_delete', ['backupId' => $backup->id], Response::HTTP_SEE_OTHER);
        }

        if (!$deleted) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('success', sprintf('La sauvegarde du %s a été supprimée.', $backup->formatCreatedAt($timeZone)));

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }
}
