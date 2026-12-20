<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\DocumentationSection;
use App\Enum\InitialImportStatus;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfiguredStorageMode;
use App\Service\DatabaseConfigurationStateResolver;
use App\Service\GeolocEncryptionKeySource;
use App\Service\InitialMapConfigurationImporter;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * In database mode, always exits with success whatever GEOLOC_OBJECTS holds: a refused or unreadable GEOLOC_OBJECTS leaves the base empty and must not stop the container.
 * Without a usable encryption key it imports nothing, so GEOLOC_OBJECTS is imported at the first start with a key.
 */
#[AsCommand(name: 'app:configuration:import-initial', description: 'Imports GEOLOC_OBJECTS into an empty configuration database')]
final readonly class ImportInitialMapConfigurationCommand
{
    /**
     * @param Closure(): InitialMapConfigurationImporter $initialMapConfigurationImporterProvider
     * @param Closure(): ConfigurationBackupRecorder $configurationBackupRecorderProvider
     * @param Closure(): ConfigurationBackupStore $configurationBackupStoreProvider
     * @param Closure(): DatabaseConfigurationStateResolver $databaseConfigurationStateResolverProvider
     * @param Closure(): GeolocEncryptionKeySource $geolocEncryptionKeySourceProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(InitialMapConfigurationImporter::class)]
        private Closure $initialMapConfigurationImporterProvider,
        #[AutowireServiceClosure(ConfigurationBackupRecorder::class)]
        private Closure $configurationBackupRecorderProvider,
        #[AutowireServiceClosure(ConfigurationBackupStore::class)]
        private Closure $configurationBackupStoreProvider,
        #[AutowireServiceClosure(DatabaseConfigurationStateResolver::class)]
        private Closure $databaseConfigurationStateResolverProvider,
        #[AutowireServiceClosure(GeolocEncryptionKeySource::class)]
        private Closure $geolocEncryptionKeySourceProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $configurationStorageMode = $this->configuredStorageMode->resolve();
        if (!$configurationStorageMode->storesConfigurationInDatabase()) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.');

            return Command::FAILURE;
        }

        if (!($this->databaseConfigurationStateResolverProvider)()->hasUsableEncryptionKey()) {
            $io->writeln(sprintf(
                'Initial import skipped: no usable encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "%s", so the maps of GEOLOC_OBJECTS cannot be stored. They are imported at the first start with a key (see %s).',
                ($this->geolocEncryptionKeySourceProvider)()->keyFilePath(),
                DocumentationSection::DatabaseModeStartup->pointer(),
            ));

            // The container starts not configured yet: a missing key must not stop it.
            return Command::SUCCESS;
        }

        $importStatus = ($this->initialMapConfigurationImporterProvider)()->importWhenDatabaseIsEmpty();

        $importStatusLine = match ($importStatus) {
            InitialImportStatus::Imported => 'Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.',
            InitialImportStatus::DatabaseAlreadyHoldsMaps => 'Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.',
            InitialImportStatus::NothingToImport => 'Initial import skipped: GEOLOC_OBJECTS holds no map to import.',
            InitialImportStatus::InvalidConfiguration => 'Initial import aborted: GEOLOC_OBJECTS holds invalid values, no map was imported. The errors are logged above.',
            InitialImportStatus::UnreadableConfiguration => 'Initial import aborted: GEOLOC_OBJECTS cannot be read, no map was imported. The error is logged above.',
        };
        $io->writeln($importStatusLine);

        // An installation upgraded to a version with backups holds maps but no backup yet.
        $recordsInitialBackup = match ($importStatus) {
            InitialImportStatus::Imported => true,
            InitialImportStatus::DatabaseAlreadyHoldsMaps => [] === ($this->configurationBackupStoreProvider)()->list(),
            InitialImportStatus::NothingToImport,
            InitialImportStatus::InvalidConfiguration,
            InitialImportStatus::UnreadableConfiguration => false,
        };
        if (!$recordsInitialBackup) {
            // A refused or unreadable GEOLOC_OBJECTS must not stop the container: the app starts with an empty base.
            return Command::SUCCESS;
        }

        $backupRecordingResult = ($this->configurationBackupRecorderProvider)()->record(ConfigurationBackupReason::Initial);
        $backupId = $backupRecordingResult->backup->id ?? '';

        $backupLine = match ($backupRecordingResult->status) {
            ConfigurationBackupRecordingStatus::Created => sprintf('Initial backup written: %s.', $backupId),
            ConfigurationBackupRecordingStatus::IdenticalToNewest => sprintf('Initial backup skipped: the configuration is identical to backup %s.', $backupId),
            ConfigurationBackupRecordingStatus::EmptyConfiguration => 'Initial backup skipped: the configuration holds no map.',
            ConfigurationBackupRecordingStatus::UnreadableConfiguration,
            ConfigurationBackupRecordingStatus::Failed => 'Initial backup failed: the error is logged.',
        };
        $io->writeln($backupLine);

        // A failed initial backup must not stop the container: the import itself succeeded.
        return Command::SUCCESS;
    }
}
