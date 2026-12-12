<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Service\ConfigurationBackupRecording;
use LogicException;

/**
 * For an AbstractController that holds the ClockInterface in $clock.
 */
trait NamesThePreviousStateBackupTrait
{
    /**
     * @param string $doneMessage e.g. La carte « fleet » a été supprimée.
     */
    private function addFlashesNamingThePreviousState(string $doneMessage, ConfigurationBackupRecording $beforeChangeRecording): void
    {
        /** @var list<array{string, string}> $flashes */
        $flashes = match ($beforeChangeRecording->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest => [
                ['success', $this->buildPreviousStateMessage($doneMessage, $beforeChangeRecording)],
            ],
            ConfigurationBackupRecordingStatus::EmptyConfiguration => [
                ['success', $doneMessage],
            ],
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => [
                ['success', $doneMessage],
                ['warning', sprintf(
                    "Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (%s).",
                    implode(' ; ', $beforeChangeRecording->unreadableObjectLabels),
                )],
            ],
            ConfigurationBackupRecordingStatus::Failed => [
                ['success', $doneMessage],
                ['warning', "Aucune sauvegarde de l'état précédent : elle n'a pas pu être écrite."],
            ],
        };

        foreach ($flashes as [$flashType, $flashMessage]) {
            $this->addFlash($flashType, $flashMessage);
        }
    }

    private function buildPreviousStateMessage(string $doneMessage, ConfigurationBackupRecording $beforeChangeRecording): string
    {
        $previousStateBackup = $beforeChangeRecording->backup
            ?? throw new LogicException('A created or identical backup recording always holds its backup.');

        return sprintf(
            "%s L'état précédent est dans la sauvegarde « %s » du %s.",
            $doneMessage,
            $previousStateBackup->reason->getFrenchLabel(),
            $previousStateBackup->formatCreatedAt($this->clock->now()->getTimezone()),
        );
    }
}
