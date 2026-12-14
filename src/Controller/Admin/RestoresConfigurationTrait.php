<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementStatus;
use App\Form\RestoreWithoutPriorBackupOption;
use App\Service\ConfigurationReplacementOutcome;
use Closure;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that holds the ClockInterface in $clock.
 */
trait RestoresConfigurationTrait
{
    use NamesThePreviousStateBackupTrait;
    use WarnsWhenConfigurationBackupFailedTrait;

    /**
     * Every outcome but a refusal by the validation answers with a redirect: after a failed replacement the EntityManager is closed.
     *
     * @param string              $restoredMessage                      e.g. La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 cartes.
     * @param Closure(): Response $renderRefusedByValidation
     * @param string              $confirmationPageUrl                  the page holding the checkbox that allows the restore anyway
     * @param string|null         $beforeRestoreBackupFailedRedirectUrl where to try again after the before-restore backup could not be written, null for the backups page
     * @param string|null         $configurationChangedMessage          null for the message of a stored backup restore
     */
    private function respondToConfigurationRestoreOutcome(
        ConfigurationReplacementOutcome $restoreOutcome,
        string $restoredMessage,
        Closure $renderRefusedByValidation,
        string $confirmationPageUrl,
        ?string $beforeRestoreBackupFailedRedirectUrl = null,
        ?string $configurationChangedMessage = null,
    ): Response {
        return match ($restoreOutcome->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulRestore($restoreOutcome, $restoredMessage),
            ConfigurationReplacementStatus::RefusedByValidation => $renderRefusedByValidation(),
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration => $this->redirectWithRestoreError(
                $this->describeRefusedRestoreOfUnreadableCurrentConfiguration($restoreOutcome),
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

    private function redirectAfterSuccessfulRestore(ConfigurationReplacementOutcome $restoreOutcome, string $restoredMessage): Response
    {
        // Flashed only once restored: a refused restore leads back to the preview, which already lists them.
        foreach ($restoreOutcome->analysis->warnings as $analysisWarning) {
            $this->addFlash('warning', sprintf('Avertissement : %s', $analysisWarning));
        }

        $beforeReplacementRecording = $restoreOutcome->getBeforeReplacementRecording();

        if (ConfigurationBackupRecordingStatus::Failed === $beforeReplacementRecording->status) {
            throw new LogicException('A restore never goes on after a failed backup of the current configuration.');
        }

        $this->addFlashesNamingThePreviousState(
            $restoredMessage,
            $beforeReplacementRecording,
            emptyConfigurationInformation: 'Aucune sauvegarde « Avant restauration » : la configuration remplacée ne contenait aucune carte.',
            unreadableConfigurationWarningFormat: 'Aucune sauvegarde « Avant restauration » : la configuration remplacée contenait des objets illisibles (%s).',
        );

        $this->warnWhenConfigurationBackupFailed($restoreOutcome->getAfterReplacementRecording());

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }

    private function describeRefusedRestoreOfUnreadableCurrentConfiguration(ConfigurationReplacementOutcome $restoreOutcome): string
    {
        $unreadableCurrentConfigurationDescription = sprintf(
            RestoreWithoutPriorBackupOption::UNREADABLE_CURRENT_CONFIGURATION_FORMAT,
            implode(RestoreWithoutPriorBackupOption::UNREADABLE_OBJECT_LABEL_SEPARATOR, $restoreOutcome->getBeforeReplacementRecording()->unreadableObjectLabels),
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
