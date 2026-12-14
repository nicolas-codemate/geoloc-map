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
    use OffersRestoreWithoutPriorBackupTrait;
    use WarnsWhenConfigurationBackupFailedTrait;

    /**
     * Every outcome but a refusal by the validation answers with a redirect: after a failed replacement the EntityManager is closed.
     *
     * @param string                   $restoredMessage                          e.g. La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 cartes.
     * @param Closure(): Response      $renderRefusedByValidation
     * @param string                   $refusedUnreadableRedirectRouteName       the page holding the checkbox that allows the restore anyway
     * @param array<string, string>    $refusedUnreadableRedirectRouteParameters
     * @param string                   $retryRouteName                           where to try again after the before-restore backup could not be written
     * @param string|null              $configurationChangedMessage              null for the message of a stored backup restore
     */
    private function respondToConfigurationRestoreOutcome(
        ConfigurationReplacementOutcome $restoreOutcome,
        string $restoredMessage,
        Closure $renderRefusedByValidation,
        string $refusedUnreadableRedirectRouteName,
        array $refusedUnreadableRedirectRouteParameters = [],
        string $retryRouteName = 'admin_backups',
        ?string $configurationChangedMessage = null,
    ): Response {
        return match ($restoreOutcome->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulRestore($restoreOutcome, $restoredMessage),
            ConfigurationReplacementStatus::RefusedByValidation => $renderRefusedByValidation(),
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration => $this->redirectWithRestoreError(
                sprintf(
                    "La restauration a été refusée : la configuration actuelle ne peut pas être sauvegardée d'abord, car des objets ne peuvent pas être déchiffrés (%s). La restaurer les perdrait sans retour possible. Cochez « %s » pour restaurer quand même.",
                    implode(' ; ', $restoreOutcome->beforeReplacementRecording->unreadableObjectLabels ?? []),
                    RestoreWithoutPriorBackupOption::LABEL,
                ),
                $refusedUnreadableRedirectRouteName,
                [...$refusedUnreadableRedirectRouteParameters, self::OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER => '1'],
            ),
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => $this->redirectWithRestoreError(
                "La restauration a été refusée : la sauvegarde « Avant restauration » n'a pas pu être écrite. La configuration n'a pas été modifiée.",
                $retryRouteName,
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

        $beforeReplacementRecording = $restoreOutcome->beforeReplacementRecording
            ?? throw new LogicException('A restored configuration always has its before-restore recording.');

        if (ConfigurationBackupRecordingStatus::Failed === $beforeReplacementRecording->status) {
            throw new LogicException('A restore never goes on after a failed backup of the current configuration.');
        }

        $this->addFlashesNamingThePreviousState(
            $restoredMessage,
            $beforeReplacementRecording,
            emptyConfigurationInformation: 'Aucune sauvegarde « Avant restauration » : la configuration remplacée ne contenait aucune carte.',
            unreadableConfigurationWarningFormat: 'Aucune sauvegarde « Avant restauration » : la configuration remplacée contenait des objets illisibles (%s).',
        );

        $afterReplacementRecording = $restoreOutcome->afterReplacementRecording
            ?? throw new LogicException('A restored configuration always has its after-restore recording.');
        $this->warnWhenConfigurationBackupFailed($afterReplacementRecording);

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, string> $routeParameters
     */
    private function redirectWithRestoreError(string $errorMessage, string $routeName = 'admin_backups', array $routeParameters = []): Response
    {
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute($routeName, $routeParameters, Response::HTTP_SEE_OTHER);
    }
}
