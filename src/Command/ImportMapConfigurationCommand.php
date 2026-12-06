<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationSource;
use App\Exception\StaleConfigurationImportException;
use App\Service\MapConfigurationImporter;
use App\Service\MapConfigurationImportPreview;
use Closure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Replaces every stored map with the maps of the file: a stored map missing from the file is deleted.
 */
#[AsCommand(name: 'app:configuration:import', description: 'Replaces the stored configuration with the maps of a GEOLOC_OBJECTS JSON file')]
final readonly class ImportMapConfigurationCommand
{
    /**
     * @param Closure(): MapConfigurationImporter $mapConfigurationImporterProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_SOURCE')]
        private string $configuredSourceValue,
        #[AutowireServiceClosure(MapConfigurationImporter::class)]
        private Closure $mapConfigurationImporterProvider,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Path of the GEOLOC_OBJECTS JSON file to import')]
        string $filePath,
        #[Option(description: 'Checks the file and shows the preview without writing anything')]
        bool $dryRun = false,
    ): int {
        $configurationSource = ConfigurationSource::fromEnvironmentValue($this->configuredSourceValue);

        $importIsPossible = match ($configurationSource) {
            ConfigurationSource::Json => false,
            ConfigurationSource::Database => true,
        };

        if (!$importIsPossible) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.');

            return Command::FAILURE;
        }

        $fileContents = $this->readFileContents($filePath);
        if (null === $fileContents) {
            $io->error(sprintf('Cannot read the file %s.', OutputFormatter::escape($filePath)));

            return Command::FAILURE;
        }

        $mapConfigurationImporter = ($this->mapConfigurationImporterProvider)();
        $importAnalysis = $mapConfigurationImporter->analyseFileContents($fileContents);

        if ([] !== $importAnalysis->warnings) {
            $io->section('Warnings');
            $io->listing($this->escapeLines($importAnalysis->warnings));
        }

        if ($importAnalysis->hasErrors() || null === $importAnalysis->preview) {
            $io->section('Errors');
            $io->listing($this->escapeLines($importAnalysis->errors));
            $io->error('No map was imported.');

            return Command::FAILURE;
        }

        $this->displayPreview($io, $importAnalysis->preview);

        if ($dryRun) {
            $io->note('Dry run: nothing was written.');

            return Command::SUCCESS;
        }

        try {
            $mapConfigurationImporter->replaceConfiguration($importAnalysis, $importAnalysis->configurationFingerprint);
        } catch (StaleConfigurationImportException) {
            $io->error('The stored configuration changed during the import: no map was replaced. Run the import again.');

            return Command::FAILURE;
        }

        $io->success(sprintf(
            '%d map(s) imported: the stored configuration is replaced.',
            count($importAnalysis->normalizedMapConfigurations),
        ));

        return Command::SUCCESS;
    }

    /**
     * Reads one byte past the size limit at most, so the importer refuses a larger file without it being loaded whole.
     */
    private function readFileContents(string $filePath): ?string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return null;
        }

        $fileContents = file_get_contents($filePath, false, null, 0, MapConfigurationImporter::MAXIMUM_FILE_SIZE_IN_BYTES + 1);
        if (false === $fileContents) {
            return null;
        }

        return $fileContents;
    }

    private function displayPreview(SymfonyStyle $io, MapConfigurationImportPreview $preview): void
    {
        $io->section('Preview');
        $io->listing([
            $this->formatMapNamesLine('Added', $preview->addedMapNames),
            $this->formatMapNamesLine('Modified', $preview->modifiedMapNames),
            $this->formatMapNamesLine('Deleted', $preview->deletedMapNames),
            $this->formatMapNamesLine('Unchanged', $preview->unchangedMapNames),
        ]);

        if ([] !== $preview->notes) {
            $io->note($this->escapeLines($preview->notes));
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
