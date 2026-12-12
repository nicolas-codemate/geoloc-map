<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that holds the PendingConfigurationImportSession in $pendingConfigurationImportSession.
 */
trait DiscardsPendingConfigurationImportTrait
{
    private const string NO_PENDING_IMPORT_MESSAGE = 'Aucun import en attente : déposez à nouveau le fichier.';

    private const string REFUSED_PENDING_IMPORT_MESSAGE = 'Le fichier en attente a été refusé : déposez-le à nouveau pour voir les erreurs.';

    private function discardPendingImportAndRedirect(string $errorMessage): Response
    {
        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Import);
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
    }
}
