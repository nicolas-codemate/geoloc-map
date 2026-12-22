<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementKind;
use App\Exception\InvalidEncryptionKeyException;
use App\Exception\StaleConfigurationImportException;
use App\Model\MapConfigurationImportPreview;
use App\Security\ThrowableLogDescriber;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfiguredStorageMode;
use App\Service\GeolocEncryptionKeyChecker;
use App\Service\MapConfigurationImporter;
use Closure;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Replaces every stored map with the maps of the file: a stored map missing from the file is deleted.
 */
#[AsCommand(name: 'app:configuration:import', description: 'Replaces the stored configuration with the maps of a GEOLOC_OBJECTS JSON file')]
#[WithMonologChannel('configuration_backup')]
final readonly class ImportMapConfigurationCommand
{
    /**
     * @param Closure(): MapConfigurationImporter $mapConfigurationImporterProvider
     * @param Closure(): ConfigurationBackupRecorder $configurationBackupRecorderProvider
     * @param Closure(): GeolocEncryptionKeyChecker $geolocEncryptionKeyCheckerProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(MapConfigurationImporter::class)]
        private Closure $mapConfigurationImporterProvider,
        #[AutowireServiceClosure(ConfigurationBackupRecorder::class)]
        private Closure $configurationBackupRecorderProvider,
        #[AutowireServiceClosure(GeolocEncryptionKeyChecker::class)]
        private Closure $geolocEncryptionKeyCheckerProvider,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Path of the GEOLOC_OBJECTS JSON file to import')]
        string $filePath,
        #[Option(description: 'Checks the file and shows the preview without writing anything')]
        bool $dryRun = false,
    ): int {
        $configurationStorageMode = $this->configuredStorageMode->resolve();
        if (!$configurationStorageMode->storesConfigurationInDatabase()) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.');

            return Command::FAILURE;
        }

        // Without a key, the import would fail at the first query parameter it encrypts.
        try {
            ($this->geolocEncryptionKeyCheckerProvider)()->assertKeyIsValid();
        } catch (InvalidEncryptionKeyException $invalidEncryptionKeyException) {
            $io->error(sprintf('%s No map was imported.', $invalidEncryptionKeyException->getMessage()));

            return Command::FAILURE;
        }

        // Reads the file whole, without the size limit of the administration upload, so an export of any size can be imported back.
        try {
            $fileContents = $this->filesystem->readFile($filePath);
        } catch (IOException $ioException) {
            $io->error(sprintf('Cannot read the file %s. %s', $filePath, $ioException->getMessage()));

            return Command::FAILURE;
        }

        $mapConfigurationImporter = ($this->mapConfigurationImporterProvider)();
        $importAnalysisResult = $mapConfigurationImporter->analyseFileContents($fileContents);

        if ([] !== $importAnalysisResult->warnings) {
            $io->section('Warnings');
            $io->listing($this->escapeLines($importAnalysisResult->warnings));
        }

        if ($importAnalysisResult->hasErrors()) {
            $io->section('Errors');
            $io->listing($this->escapeLines($importAnalysisResult->errors));
            $io->error('No map was imported.');

            return Command::FAILURE;
        }

        try {
            $importPreview = $mapConfigurationImporter->buildPreview($importAnalysisResult);
        } catch (Throwable $exception) {
            return $this->failWithoutReplacingAnyMap($io, $exception);
        }

        $this->displayPreview($io, $importPreview);

        if ($dryRun) {
            $io->note('Dry run: nothing was written.');

            return Command::SUCCESS;
        }

        try {
            $mapConfigurationImporter->replaceConfiguration($importAnalysisResult, $importPreview->configurationFingerprint);
        } catch (StaleConfigurationImportException) {
            $io->error('The stored configuration changed during the import: no map was replaced. Run the import again.');

            return Command::FAILURE;
        } catch (Throwable $exception) {
            return $this->failWithoutReplacingAnyMap($io, $exception);
        }

        $backupRecordingResult = ($this->configurationBackupRecorderProvider)()->record(ConfigurationBackupReason::Import);

        $io->success(sprintf(
            '%d map(s) imported: the stored configuration is replaced.',
            count($importAnalysisResult->normalizedMapConfigurations),
        ));

        $backupFailed = match ($backupRecordingResult->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            ConfigurationBackupRecordingStatus::EmptyConfiguration => false,
            ConfigurationBackupRecordingStatus::UnreadableConfiguration,
            ConfigurationBackupRecordingStatus::Failed => true,
        };
        if ($backupFailed) {
            $io->warning('The configuration is imported, but the backup failed: the error is logged.');
        }

        // The import is committed: a failed backup only warns, a retry would import the same file again.
        return Command::SUCCESS;
    }

    private function failWithoutReplacingAnyMap(SymfonyStyle $io, Throwable $exception): int
    {
        $this->logger->error(sprintf(ConfigurationReplacementKind::Import->getFailureLogMessageFormat(), ThrowableLogDescriber::describe($exception)));
        $io->error('The import failed, the error is logged: no map was replaced.');

        return Command::FAILURE;
    }

    private function displayPreview(SymfonyStyle $io, MapConfigurationImportPreview $preview): void
    {
        $io->section('Preview');
        $io->listing([
            $this->formatMapNamesLine('Added', $preview->addedMapNames),
            $this->formatMapNamesLine('Modified', $preview->listModifiedMapNames()),
            $this->formatMapNamesLine('Deleted', $preview->deletedMapNames),
            $this->formatMapNamesLine('Unchanged', $preview->unchangedMapNames),
        ]);

        if ([] !== $preview->notes) {
            $io->note($preview->notes);
        }
    }

    /**
     * @param list<string> $mapNames
     */
    private function formatMapNamesLine(string $label, array $mapNames): string
    {
        $mapNamesText = [] === $mapNames ? '-' : implode(', ', $mapNames);

        return sprintf('%s (%d): %s', $label, count($mapNames), OutputFormatter::escape($mapNamesText));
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
