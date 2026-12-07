<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\InitialImportOutcome;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupStore;
use App\Service\InitialMapConfigurationImporter;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Always exits with success: a refused or unreadable GEOLOC_OBJECTS leaves the base empty and must not stop the container.
 */
#[AsCommand(name: 'app:configuration:import-initial', description: 'Imports GEOLOC_OBJECTS into an empty configuration database')]
final readonly class ImportInitialMapConfigurationCommand
{
    /**
     * @param Closure(): ConfigurationBackupRecorder $configurationBackupRecorderProvider
     * @param Closure(): ConfigurationBackupStore $configurationBackupStoreProvider
     */
    public function __construct(
        private InitialMapConfigurationImporter $initialMapConfigurationImporter,
        #[AutowireServiceClosure(ConfigurationBackupRecorder::class)]
        private Closure $configurationBackupRecorderProvider,
        #[AutowireServiceClosure(ConfigurationBackupStore::class)]
        private Closure $configurationBackupStoreProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $importOutcome = $this->initialMapConfigurationImporter->importWhenDatabaseIsEmpty();

        $outcomeLine = match ($importOutcome) {
            InitialImportOutcome::Imported => 'Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.',
            InitialImportOutcome::DatabaseAlreadyHoldsMaps => 'Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.',
            InitialImportOutcome::NothingToImport => 'Initial import skipped: GEOLOC_OBJECTS holds no map to import.',
            InitialImportOutcome::InvalidConfiguration => 'Initial import aborted: GEOLOC_OBJECTS holds invalid values, no map was imported. The errors are logged above.',
            InitialImportOutcome::UnreadableConfiguration => 'Initial import aborted: GEOLOC_OBJECTS cannot be read, no map was imported. The error is logged above.',
        };
        $io->writeln($outcomeLine);

        // An installation upgraded to a version with backups holds maps but no snapshot yet.
        $recordsInitialBackup = match ($importOutcome) {
            InitialImportOutcome::Imported => true,
            InitialImportOutcome::DatabaseAlreadyHoldsMaps => [] === ($this->configurationBackupStoreProvider)()->list(),
            InitialImportOutcome::NothingToImport,
            InitialImportOutcome::InvalidConfiguration,
            InitialImportOutcome::UnreadableConfiguration => false,
        };
        if (!$recordsInitialBackup) {
            return Command::SUCCESS;
        }

        $backupRecording = ($this->configurationBackupRecorderProvider)()->record(ConfigurationBackupReason::Initial);
        $backupId = $backupRecording->backup->id ?? '';

        $backupLine = match ($backupRecording->status) {
            ConfigurationBackupRecordingStatus::Created => sprintf('Initial backup written: %s.', $backupId),
            ConfigurationBackupRecordingStatus::IdenticalToNewest => sprintf('Initial backup skipped: the configuration is identical to backup %s.', $backupId),
            ConfigurationBackupRecordingStatus::EmptyConfiguration => 'Initial backup skipped: the configuration holds no map.',
            ConfigurationBackupRecordingStatus::UnreadableConfiguration,
            ConfigurationBackupRecordingStatus::Failed => 'Initial backup failed: the error is logged.',
        };
        $io->writeln($backupLine);

        return Command::SUCCESS;
    }
}
