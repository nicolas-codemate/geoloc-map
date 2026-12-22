<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementStatus;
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

    /**
     * Every result answers with a redirect: after a failed replacement the EntityManager is closed.
     *
     * @param string      $restoredMessage                      e.g. La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 cartes.
     * @param string      $confirmationPageUrl                  the page that checks the contents again, and holds the checkbox that allows the restore anyway
     * @param string|null $beforeRestoreBackupFailedRedirectUrl where to try again after the before-restore backup could not be written, null for the backups page
     * @param string|null $configurationChangedMessage          null for the message of a stored backup restore
     */
    private function respondToConfigurationRestoreResult(
        ConfigurationReplacementResult $restoreResult,
        string $restoredMessage,
        string $confirmationPageUrl,
        ?string $beforeRestoreBackupFailedRedirectUrl = null,
        ?string $configurationChangedMessage = null,
    ): Response {
        return match ($restoreResult->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulRestore($restoreResult, $restoredMessage),
            // The confirmation page lists the errors.
            ConfigurationReplacementStatus::RefusedByValidation => $this->redirectWithRestoreError(
                "La restauration a été refusée : la configuration n'a pas été modifiée.",
                $confirmationPageUrl,
            ),
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration => $this->redirectWithRestoreError(
                $this->describeRefusedRestoreOfUnreadableCurrentConfiguration($restoreResult),
                $confirmationPageUrl,
            ),
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => $this->redirectWithRestoreError(
                "La restauration a été refusée : la sauvegarde « Avant restauration » n'a pas pu être écrite. La configuration n'a pas été modifiée.",
                $beforeRestoreBackupFailedRedirectUrl,
            ),
            ConfigurationReplacementStatus::ConfigurationChanged => $this->redirectWithRestoreError(
                $configurationChangedMessage ?? "La configuration a changé depuis l'aperçu : rien n'a été remplacé. Recommencez pour voir le nouvel aperçu.",
            ),
            ConfigurationReplacementStatus::StorageFailed => $this->redirectWithRestoreError(
                "La restauration a échoué : la configuration n'a pas été modifiée.",
            ),
        };
    }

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
            implode(StoredMapPivot::UNREADABLE_OBJECT_LABEL_SEPARATOR, $restoreResult->getBeforeReplacementRecordingResult()->unreadableObjectLabels),
        );

        return sprintf(
            "La restauration a été refusée : %s La restaurer les perdrait sans retour possible. Cochez « %s » pour restaurer quand même.",
            lcfirst($unreadableCurrentConfigurationDescription),
            RestoreWithoutPriorBackupOption::LABEL,
        );
    }

    private function redirectWithRestoreError(string $errorMessage, ?string $redirectUrl = null): Response
    {
        $this->addFlash('error', $errorMessage);

        return $this->redirect($redirectUrl ?? $this->generateUrl('admin_backups'), Response::HTTP_SEE_OTHER);
    }
}
