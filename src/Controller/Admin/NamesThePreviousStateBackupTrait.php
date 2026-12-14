<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Model\ConfigurationBackupRecordingResult;
use LogicException;

/**
 * For an AbstractController that holds the ClockInterface in $clock.
 */
trait NamesThePreviousStateBackupTrait
{
    private const string UNREADABLE_PREVIOUS_STATE_WARNING_FORMAT = "Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (%s).";

    /**
     * @param string      $doneMessage                          e.g. La carte « fleet » a été supprimée.
     * @param string|null $emptyConfigurationInformation        flashed when the previous state held no map; nothing is flashed when null
     * @param string      $unreadableConfigurationWarningFormat a sprintf format receiving the labels of the objects that cannot be decrypted
     */
    private function addFlashesNamingThePreviousState(
        string $doneMessage,
        ConfigurationBackupRecordingResult $beforeChangeRecordingResult,
        ?string $emptyConfigurationInformation = null,
        string $unreadableConfigurationWarningFormat = self::UNREADABLE_PREVIOUS_STATE_WARNING_FORMAT,
    ): void
    {
        /** @var list<array{string, string}> $flashes */
        $flashes = match ($beforeChangeRecordingResult->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest => [
                ['success', $this->buildPreviousStateMessage($doneMessage, $beforeChangeRecordingResult)],
            ],
            ConfigurationBackupRecordingStatus::EmptyConfiguration => null === $emptyConfigurationInformation
                ? [['success', $doneMessage]]
                : [['success', $doneMessage], ['info', $emptyConfigurationInformation]],
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => [
                ['success', $doneMessage],
                ['warning', sprintf(
                    $unreadableConfigurationWarningFormat,
                    implode(' ; ', $beforeChangeRecordingResult->unreadableObjectLabels),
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

    private function buildPreviousStateMessage(string $doneMessage, ConfigurationBackupRecordingResult $beforeChangeRecordingResult): string
    {
        $previousStateBackup = $beforeChangeRecordingResult->backup
            ?? throw new LogicException('A created or identical backup recording always holds its backup.');

        return sprintf(
            "%s L'état précédent est dans la sauvegarde « %s » du %s.",
            $doneMessage,
            $previousStateBackup->reason->getFrenchLabel(),
            $previousStateBackup->formatCreatedAt($this->clock->now()->getTimezone()),
        );
    }
}
