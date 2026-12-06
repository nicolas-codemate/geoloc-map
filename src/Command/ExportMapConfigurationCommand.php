<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationSource;
use App\Exception\UnreadableConfigurationExportException;
use App\Service\MapConfigurationExporter;
use Closure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Without a file path, prints only the JSON on stdout, so that it can be redirected to a file; the other lines go to stderr.
 */
#[AsCommand(name: 'app:configuration:export', description: 'Exports the stored configuration as a GEOLOC_OBJECTS JSON file, query parameters in clear')]
final readonly class ExportMapConfigurationCommand
{
    private const string PLAINTEXT_WARNING = 'The export holds the query parameters (API keys) in clear: keep it out of shared folders and backups, and delete it once used.';

    private const int EXPORT_FILE_PERMISSIONS = 0o600;

    /**
     * @param Closure(): MapConfigurationExporter $mapConfigurationExporterProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_SOURCE')]
        private string $configuredSourceValue,
        #[AutowireServiceClosure(MapConfigurationExporter::class)]
        private Closure $mapConfigurationExporterProvider,
        private Filesystem $filesystem,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[Argument(description: 'Path of the file to write; without it, the JSON is printed on the standard output')]
        ?string $filePath = null,
    ): int {
        $errorIo = $io->getErrorStyle();

        $configurationSource = ConfigurationSource::fromEnvironmentValue($this->configuredSourceValue);

        $exportIsPossible = match ($configurationSource) {
            ConfigurationSource::Json => false,
            ConfigurationSource::Database => true,
        };

        if (!$exportIsPossible) {
            $errorIo->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to export.');

            return Command::FAILURE;
        }

        try {
            $exportedJson = ($this->mapConfigurationExporterProvider)()->exportAsJson();
        } catch (UnreadableConfigurationExportException $unreadableConfigurationExportException) {
            $errorIo->listing(array_map(OutputFormatter::escape(...), $unreadableConfigurationExportException->unreadableObjectLabels));
            $errorIo->error(sprintf(
                'Export refused: %d object(s) cannot be decrypted, nothing was written. Check GEOLOC_ENCRYPTION_KEY.',
                count($unreadableConfigurationExportException->unreadableObjectLabels),
            ));

            return Command::FAILURE;
        }

        if (null === $filePath) {
            // Raw and at quiet level: the console formatter would alter a value holding "<info>", and -q would drop the JSON.
            $output->write($exportedJson, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
            $errorIo->warning(self::PLAINTEXT_WARNING);

            return Command::SUCCESS;
        }

        try {
            $this->writeExportFile($filePath, $exportedJson);
        } catch (IOException $ioException) {
            $errorIo->error(OutputFormatter::escape($ioException->getMessage()));

            return Command::FAILURE;
        }

        $io->success(sprintf('Configuration exported to %s.', OutputFormatter::escape($filePath)));
        $errorIo->warning(self::PLAINTEXT_WARNING);

        return Command::SUCCESS;
    }

    /**
     * Restricts the permissions before writing, so the API keys are never readable by other users, even for a moment.
     */
    private function writeExportFile(string $filePath, string $exportedJson): void
    {
        $this->filesystem->touch($filePath);
        $this->filesystem->chmod($filePath, self::EXPORT_FILE_PERMISSIONS);
        $this->filesystem->dumpFile($filePath, $exportedJson);
    }
}
