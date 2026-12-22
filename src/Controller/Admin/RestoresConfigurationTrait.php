<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Form\RestoreWithoutPriorBackupOption;
use App\Model\ConfigurationReplacementResult;
use App\Model\StoredMapPivot;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that holds the ClockInterface in $clock.
 */
trait RestoresConfigurationTrait
{
    use AnnouncesConfigurationReplacementTrait;

    private const string BEFORE_RESTORE_BACKUP_FAILED_MESSAGE = "La restauration a été refusée : la sauvegarde « Avant restauration » n'a pas pu être écrite. La configuration n'a pas été modifiée.";

    private const string RESTORE_FAILED_MESSAGE = "La restauration a échoué : la configuration n'a pas été modifiée.";

    /**
     * @param string $restoredMessage e.g. La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 cartes.
     */
    private function redirectAfterSuccessfulRestore(ConfigurationReplacementResult $restoreResult, string $restoredMessage): Response
    {
        if (ConfigurationBackupRecordingStatus::Failed === $restoreResult->getBeforeReplacementRecordingResult()->status) {
            throw new LogicException('A restore never goes on after a failed backup of the current configuration.');
        }

        return $this->redirectAfterSuccessfulReplacement(
            $restoreResult,
            $restoredMessage,
            'admin_backups',
            emptyConfigurationInformation: 'Aucune sauvegarde « Avant restauration » : la configuration remplacée ne contenait aucune carte.',
            unreadableConfigurationWarningFormat: 'Aucune sauvegarde « Avant restauration » : la configuration remplacée contenait des objets illisibles (%s).',
        );
    }

    private function describeRefusedRestoreOfUnreadableCurrentConfiguration(ConfigurationReplacementResult $restoreResult): string
    {
        $unreadableCurrentConfigurationDescription = sprintf(
            RestoreWithoutPriorBackupOption::UNREADABLE_CURRENT_CONFIGURATION_FORMAT,
            StoredMapPivot::joinUnreadableObjectLabels($restoreResult->getBeforeReplacementRecordingResult()->unreadableObjectLabels),
        );

        return sprintf(
            "La restauration a été refusée : %s La restaurer les perdrait sans retour possible. Cochez « %s » pour restaurer quand même.",
            lcfirst($unreadableCurrentConfigurationDescription),
            RestoreWithoutPriorBackupOption::LABEL,
        );
    }
}
