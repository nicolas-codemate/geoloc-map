<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that holds the PendingConfigurationImportSession in $pendingConfigurationImportSession.
 */
trait DiscardsPendingConfigurationTrait
{
    private const string REFUSED_PENDING_FILE_MESSAGE = 'Le fichier en attente a été refusé : déposez-le à nouveau pour voir les erreurs.';

    private function discardPendingConfigurationAndRedirect(PendingConfigurationPurpose $purpose, string $errorMessage): Response
    {
        $this->pendingConfigurationImportSession->discard($purpose);
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute($purpose->getUploadPageRouteName(), [], Response::HTTP_SEE_OTHER);
    }

    private function discardMissingPendingConfigurationAndRedirect(PendingConfigurationPurpose $purpose): Response
    {
        return $this->discardPendingConfigurationAndRedirect($purpose, match ($purpose) {
            PendingConfigurationPurpose::Import => 'Aucun import en attente : déposez à nouveau le fichier.',
            PendingConfigurationPurpose::Restore => 'Aucune restauration en attente : déposez à nouveau le fichier.',
        });
    }
}
