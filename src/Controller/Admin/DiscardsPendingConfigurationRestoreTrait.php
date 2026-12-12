<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that holds the PendingConfigurationImportSession in $pendingConfigurationImportSession.
 */
trait DiscardsPendingConfigurationRestoreTrait
{
    private const string NO_PENDING_RESTORE_MESSAGE = 'Aucune restauration en attente : déposez à nouveau le fichier.';

    private const string REFUSED_PENDING_RESTORE_MESSAGE = 'Le fichier en attente a été refusé : déposez-le à nouveau pour voir les erreurs.';

    private function discardPendingRestoreAndRedirect(string $errorMessage): Response
    {
        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Restore);
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }
}
