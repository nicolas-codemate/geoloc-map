<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationRestoreStatus;
use App\Enum\ConfigurationSource;
use App\Exception\UnreadableConfigurationBackupException;
use App\Service\ConfigurationBackupRecording;
use App\Service\ConfigurationBackupRestorer;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfigurationRestoreOutcome;
use Closure;
use LogicException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Replaces every stored map with the maps of the backup, after writing a backup of the current configuration.
 */
#[AsCommand(name: 'app:backup:restore', description: 'Replaces the stored configuration with the maps of a backup')]
final readonly class RestoreConfigurationBackupCommand
{
    /**
     * @param Closure(): ConfigurationBackupStore    $configurationBackupStoreProvider
     * @param Closure(): ConfigurationBackupRestorer $configurationBackupRestorerProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_SOURCE')]
        private string $configuredSourceValue,
        #[AutowireServiceClosure(ConfigurationBackupStore::class)]
        private Closure $configurationBackupStoreProvider,
        #[AutowireServiceClosure(ConfigurationBackupRestorer::class)]
        private Closure $configurationBackupRestorerProvider,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Id of the backup to restore, as listed by app:backup:list')]
        string $backupId,
        #[Option(description: 'Restores even when the current configuration cannot be backed up because an object cannot be decrypted: that object is lost')]
        bool $withoutPriorBackup = false,
    ): int {
        $configurationSource = ConfigurationSource::fromEnvironmentValue($this->configuredSourceValue);
        if (!$configurationSource->storesConfigurationInDatabase()) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to restore into.');

            return Command::FAILURE;
        }

        try {
            $backupContents = ($this->configurationBackupStoreProvider)()->readDecryptedContents($backupId);
        } catch (UnreadableConfigurationBackupException $exception) {
            $io->error(sprintf('%s Nothing was restored.', OutputFormatter::escape($exception->getMessage())));

            return Command::FAILURE;
        }

        $restoreOutcome = ($this->configurationBackupRestorerProvider)()->restore($backupContents, $withoutPriorBackup);

        if ([] !== $restoreOutcome->analysis->warnings) {
            $io->section('Warnings');
            $io->listing($this->escapeLines($restoreOutcome->analysis->warnings));
        }

        switch ($restoreOutcome->status) {
            case ConfigurationRestoreStatus::Restored:
                $this->displayRestoredConfiguration($io, $restoreOutcome, $backupId);

                return Command::SUCCESS;
            case ConfigurationRestoreStatus::RefusedByValidation:
                $io->section('Errors');
                $io->listing($this->escapeLines($restoreOutcome->analysis->errors));
                $io->error(sprintf('Backup %s is refused: nothing was restored.', OutputFormatter::escape($backupId)));

                return Command::FAILURE;
            case ConfigurationRestoreStatus::RefusedUnreadableCurrentConfiguration:
                $unreadableObjectLabels = $this->getBeforeRestoreRecording($restoreOutcome)->unreadableObjectLabels;
                $io->listing($this->escapeLines($unreadableObjectLabels));
                $io->error(sprintf(
                    'Restore refused: %d object(s) of the current configuration cannot be decrypted, so it cannot be backed up first. Check GEOLOC_ENCRYPTION_KEY, or run again with --without-prior-backup to lose them.',
                    count($unreadableObjectLabels),
                ));

                return Command::FAILURE;
            case ConfigurationRestoreStatus::BeforeRestoreBackupFailed:
                $io->error('Restore refused: the current configuration could not be backed up first, the error is logged. Nothing was restored.');

                return Command::FAILURE;
            case ConfigurationRestoreStatus::ConfigurationChanged:
                $io->error('The stored configuration changed during the restore: nothing was restored. Run the restore again.');

                return Command::FAILURE;
            case ConfigurationRestoreStatus::StorageFailed:
                $io->error('The restore failed, the error is logged: nothing was restored.');

                return Command::FAILURE;
        }
    }

    private function displayRestoredConfiguration(SymfonyStyle $io, ConfigurationRestoreOutcome $restoreOutcome, string $backupId): void
    {
        $beforeRestoreRecording = $this->getBeforeRestoreRecording($restoreOutcome);

        // The before-restore backup is never skipped as identical, so IdenticalToNewest cannot happen; a failed one refuses the restore.
        $beforeRestoreLine = match ($beforeRestoreRecording->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest => sprintf(
                'The previous configuration is saved as backup %s.',
                $beforeRestoreRecording->backup->id ?? '',
            ),
            ConfigurationBackupRecordingStatus::EmptyConfiguration => 'The previous configuration held no map: no backup of it was written.',
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => sprintf(
                'The previous configuration was not backed up (--without-prior-backup): %d object(s) that could not be decrypted are lost.',
                count($beforeRestoreRecording->unreadableObjectLabels),
            ),
            ConfigurationBackupRecordingStatus::Failed => throw new LogicException('A restore never goes on after a failed backup of the current configuration.'),
        };

        $io->success([
            sprintf(
                '%d map(s) restored from backup %s: the stored configuration is replaced.',
                count($restoreOutcome->analysis->normalizedMapConfigurations),
                OutputFormatter::escape($backupId),
            ),
            $beforeRestoreLine,
        ]);

        $afterRestoreRecordingStatus = $restoreOutcome->afterRestoreRecording?->status;
        $afterRestoreBackupFailed = match ($afterRestoreRecordingStatus) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            ConfigurationBackupRecordingStatus::EmptyConfiguration => false,
            ConfigurationBackupRecordingStatus::UnreadableConfiguration,
            ConfigurationBackupRecordingStatus::Failed,
            null => true,
        };

        if ($afterRestoreBackupFailed) {
            $io->warning('The configuration is restored, but its backup failed: the error is logged.');
        }
    }

    private function getBeforeRestoreRecording(ConfigurationRestoreOutcome $restoreOutcome): ConfigurationBackupRecording
    {
        return $restoreOutcome->beforeRestoreRecording ?? throw new LogicException('Only a restore refused by the validation has no before-restore recording.');
    }

    /**
     * Object names and values quoted in the messages may hold "<", which the console formatter would read as a tag.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function escapeLines(array $lines): array
    {
        return array_map(OutputFormatter::escape(...), $lines);
    }
}
