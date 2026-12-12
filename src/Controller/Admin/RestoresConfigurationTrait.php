<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationRestoreStatus;
use App\Form\RestoreWithoutPriorBackupOption;
use App\Service\ConfigurationBackupRecording;
use App\Service\ConfigurationRestoreOutcome;
use Closure;
use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that holds the ClockInterface in $clock.
 */
trait RestoresConfigurationTrait
{
    use WarnsWhenConfigurationBackupFailedTrait;

    /**
     * Set on the page that a refusal for unreadable objects redirects to: only then does it offer to restore without a prior backup.
     */
    private const string OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER = 'offerRestoreWithoutPriorBackup';

    private function offersRestoreWithoutPriorBackup(Request $request): bool
    {
        return $request->query->getBoolean(self::OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER);
    }

    /**
     * Every outcome but a refusal by the validation answers with a redirect: after a failed replacement the EntityManager is closed.
     *
     * @param string                   $restoredMessage                          e.g. La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 carte(s).
     * @param Closure(): Response      $renderRefusedByValidation
     * @param string                   $refusedUnreadableRedirectRouteName       the page holding the checkbox that allows the restore anyway
     * @param array<string, string>    $refusedUnreadableRedirectRouteParameters
     */
    private function respondToConfigurationRestoreOutcome(
        ConfigurationRestoreOutcome $restoreOutcome,
        string $restoredMessage,
        Closure $renderRefusedByValidation,
        string $refusedUnreadableRedirectRouteName,
        array $refusedUnreadableRedirectRouteParameters = [],
    ): Response {
        return match ($restoreOutcome->status) {
            ConfigurationRestoreStatus::Restored => $this->redirectAfterSuccessfulRestore($restoreOutcome, $restoredMessage),
            ConfigurationRestoreStatus::RefusedByValidation => $renderRefusedByValidation(),
            ConfigurationRestoreStatus::RefusedUnreadableCurrentConfiguration => $this->redirectWithRestoreError(
                sprintf(
                    "La restauration a été refusée : la configuration actuelle ne peut pas être sauvegardée d'abord, car des objets ne peuvent pas être déchiffrés (%s). La restaurer les perdrait sans retour possible. Cochez « %s » pour restaurer quand même.",
                    implode(' ; ', $restoreOutcome->beforeRestoreRecording->unreadableObjectLabels ?? []),
                    RestoreWithoutPriorBackupOption::LABEL,
                ),
                $refusedUnreadableRedirectRouteName,
                [...$refusedUnreadableRedirectRouteParameters, self::OFFER_RESTORE_WITHOUT_PRIOR_BACKUP_QUERY_PARAMETER => '1'],
            ),
            ConfigurationRestoreStatus::BeforeRestoreBackupFailed => $this->redirectWithRestoreError(
                "La restauration a été refusée : la sauvegarde « Avant restauration » n'a pas pu être écrite. La configuration n'a pas été modifiée.",
            ),
            ConfigurationRestoreStatus::ConfigurationChanged => $this->redirectWithRestoreError(
                "La configuration a changé depuis l'aperçu : rien n'a été remplacé. Recommencez pour voir le nouvel aperçu.",
            ),
            ConfigurationRestoreStatus::StorageFailed => $this->redirectWithRestoreError(
                "La restauration a échoué : la configuration n'a pas été modifiée.",
            ),
        };
    }

    private function redirectAfterSuccessfulRestore(ConfigurationRestoreOutcome $restoreOutcome, string $restoredMessage): Response
    {
        // Flashed only once restored: a refused restore leads back to the preview, which already lists them.
        foreach ($restoreOutcome->analysis->warnings as $analysisWarning) {
            $this->addFlash('warning', sprintf('Avertissement : %s', $analysisWarning));
        }

        $beforeRestoreRecording = $restoreOutcome->beforeRestoreRecording
            ?? throw new LogicException('A restored configuration always has its before-restore recording.');

        /** @var list<array{string, string}> $restoreFlashes */
        $restoreFlashes = match ($beforeRestoreRecording->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest => [
                ['success', $this->buildPreviousStateMessage($restoredMessage, $beforeRestoreRecording)],
            ],
            ConfigurationBackupRecordingStatus::EmptyConfiguration => [
                ['success', $restoredMessage],
                ['info', 'Aucune sauvegarde « Avant restauration » : la configuration remplacée ne contenait aucune carte.'],
            ],
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => [
                ['success', $restoredMessage],
                ['warning', sprintf(
                    'Aucune sauvegarde « Avant restauration » : la configuration remplacée contenait des objets illisibles (%s).',
                    implode(' ; ', $beforeRestoreRecording->unreadableObjectLabels),
                )],
            ],
            ConfigurationBackupRecordingStatus::Failed => throw new LogicException('A restore never goes on after a failed backup of the current configuration.'),
        };

        foreach ($restoreFlashes as [$flashType, $flashMessage]) {
            $this->addFlash($flashType, $flashMessage);
        }

        $afterRestoreRecording = $restoreOutcome->afterRestoreRecording
            ?? throw new LogicException('A restored configuration always has its after-restore recording.');
        $this->warnWhenConfigurationBackupFailed($afterRestoreRecording);

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }

    private function buildPreviousStateMessage(string $restoredMessage, ConfigurationBackupRecording $beforeRestoreRecording): string
    {
        $previousStateBackup = $beforeRestoreRecording->backup
            ?? throw new LogicException('A created or identical backup recording always holds its backup.');

        return sprintf(
            "%s L'état précédent est dans la sauvegarde « %s » du %s.",
            $restoredMessage,
            $previousStateBackup->reason->getFrenchLabel(),
            $previousStateBackup->formatCreatedAt($this->clock->now()->getTimezone()),
        );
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
