<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Component\HttpFoundation\Request;

trait OffersRestoreWithoutPriorBackupTrait
{
    /**
     * Set on the page that a refusal for unreadable objects redirects to: only then does it offer to restore without a prior backup.
     */
    private const string OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER = 'offerRestoreWithoutPriorBackup';

    private function offersRestoreWithoutPriorBackup(Request $request): bool
    {
        return $request->query->getBoolean(self::OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER);
    }

    /**
     * @return array<string, string> the route parameter that keeps the offer on the next page, or none
     */
    private function keepOfferToRestoreWithoutPriorBackup(Request $request): array
    {
        if (!$this->offersRestoreWithoutPriorBackup($request)) {
            return [];
        }

        return [self::OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER => '1'];
    }
}
