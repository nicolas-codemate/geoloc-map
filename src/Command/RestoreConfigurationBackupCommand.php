<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementStatus;
use App\Exception\UnreadableConfigurationBackupException;
use App\Model\ConfigurationReplacementResult;
use App\Security\ThrowableLogDescriber;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfigurationReplacer;
use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use LogicException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Replaces every stored map with the maps of the backup, after writing a backup of the current configuration.
 */
#[AsCommand(name: 'app:backup:restore', description: 'Replaces the stored configuration with the maps of a backup')]
final readonly class RestoreConfigurationBackupCommand
{
    /**
     * @param Closure(): ConfigurationBackupStore    $configurationBackupStoreProvider
     * @param Closure(): ConfigurationReplacer $configurationReplacerProvider
     */
    public function __construct(
        private DatabaseModeRequirement $databaseModeRequirement,
        #[AutowireServiceClosure(ConfigurationBackupStore::class)]
        private Closure $configurationBackupStoreProvider,
        #[AutowireServiceClosure(ConfigurationReplacer::class)]
        private Closure $configurationReplacerProvider,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Id of the backup to restore, as listed by app:backup:list')]
        string $backupId,
        #[Option(description: 'Restores even when the current configuration cannot be backed up because an object cannot be decrypted: that object is lost')]
        bool $withoutPriorBackup = false,
    ): int {
        if ($this->databaseModeRequirement->refuses($io, 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to restore into.')) {
            return Command::FAILURE;
        }

        $errorIo = $io->getErrorStyle();

        try {
            $backupContents = ($this->configurationBackupStoreProvider)()->readDecryptedContents($backupId);
        } catch (UnreadableConfigurationBackupException $exception) {
            CommandOutput::writeErrorBlock($errorIo, sprintf('%s Nothing was restored.', $exception->getMessage()));

            return Command::FAILURE;
        }

        try {
            $restoreResult = ($this->configurationReplacerProvider)()->restore($backupContents, $withoutPriorBackup);
        } catch (DatabaseException $databaseException) {
            CommandOutput::writeErrorLine($io, sprintf('Restore refused: the base cannot be read (%s), nothing was restored.', ThrowableLogDescriber::describe($databaseException)));

            return Command::FAILURE;
        }

        if ([] !== $restoreResult->analysisResult->warnings) {
            $io->section('Warnings');
            CommandOutput::writeListing($io, $restoreResult->analysisResult->warnings);
        }

        switch ($restoreResult->status) {
            case ConfigurationReplacementStatus::Replaced:
                $this->displayRestoredConfiguration($io, $restoreResult, $backupId);

                return Command::SUCCESS;
            case ConfigurationReplacementStatus::RefusedByValidation:
                $errorIo->section('Errors');
                CommandOutput::writeListing($errorIo, $restoreResult->analysisResult->errors);
                CommandOutput::writeErrorBlock($errorIo, sprintf('Backup %s is refused: nothing was restored.', $backupId));

                return Command::FAILURE;
            case ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration:
                $unreadableObjectLabels = $restoreResult->getBeforeReplacementRecordingResult()->unreadableObjectLabels;
                CommandOutput::writeListing($errorIo, $unreadableObjectLabels);
                CommandOutput::writeErrorBlock($errorIo, sprintf(
                    'Restore refused: %d object(s) of the current configuration cannot be decrypted, so it cannot be backed up first. Check GEOLOC_ENCRYPTION_KEY, or run again with --without-prior-backup to lose them.',
                    count($unreadableObjectLabels),
                ));

                return Command::FAILURE;
            case ConfigurationReplacementStatus::BeforeReplacementBackupFailed:
                CommandOutput::writeErrorBlock($errorIo, 'Restore refused: the current configuration could not be backed up first, the error is logged. Nothing was restored.');

                return Command::FAILURE;
            case ConfigurationReplacementStatus::ConfigurationChanged:
                CommandOutput::writeErrorBlock($errorIo, 'The stored configuration changed during the restore: nothing was restored. Run the restore again.');

                return Command::FAILURE;
            case ConfigurationReplacementStatus::StorageFailed:
                CommandOutput::writeErrorBlock($errorIo, 'The restore failed, the error is logged: nothing was restored.');

                return Command::FAILURE;
        }
    }

    private function displayRestoredConfiguration(SymfonyStyle $io, ConfigurationReplacementResult $restoreResult, string $backupId): void
    {
        $beforeReplacementRecordingResult = $restoreResult->getBeforeReplacementRecordingResult();

        $beforeRestoreLine = match ($beforeReplacementRecordingResult->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest => sprintf(
                'The previous configuration is saved as backup %s.',
                $beforeReplacementRecordingResult->getBackup()->id,
            ),
            ConfigurationBackupRecordingStatus::EmptyConfiguration => 'The previous configuration held no map: no backup of it was written.',
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => sprintf(
                'The previous configuration was not backed up (--without-prior-backup): %d object(s) that could not be decrypted are lost.',
                count($beforeReplacementRecordingResult->unreadableObjectLabels),
            ),
            ConfigurationBackupRecordingStatus::Failed => throw new LogicException('A restore never goes on after a failed backup of the current configuration.'),
        };

        $io->success([
            sprintf(
                '%d map(s) restored from backup %s: the stored configuration is replaced.',
                $restoreResult->analysisResult->countMaps(),
                $backupId,
            ),
            $beforeRestoreLine,
        ]);

        if ($restoreResult->getAfterReplacementRecordingResult()->status->hasFailed()) {
            $io->warning('The configuration is restored, but its backup failed: the error is logged.');
        }
    }
}
