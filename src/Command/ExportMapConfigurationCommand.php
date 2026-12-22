<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\UnreadableConfigurationExportException;
use App\Security\ThrowableLogDescriber;
use App\Service\MapConfigurationExporter;
use App\Service\OwnerOnlyFileWriter;
use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * Without a file path, prints only the JSON on stdout, so that it can be redirected to a file; the other lines go to stderr.
 */
#[AsCommand(name: 'app:configuration:export', description: 'Exports the stored configuration as a GEOLOC_OBJECTS JSON file, query parameters in clear')]
final readonly class ExportMapConfigurationCommand
{
    private const string PLAINTEXT_WARNING = 'The export holds the query parameters (API keys) in clear: keep it out of shared folders and backups, and delete it once used.';

    /**
     * @param Closure(): MapConfigurationExporter $mapConfigurationExporterProvider
     */
    public function __construct(
        private DatabaseModeRequirement $databaseModeRequirement,
        #[AutowireServiceClosure(MapConfigurationExporter::class)]
        private Closure $mapConfigurationExporterProvider,
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[Argument(description: 'Path of the file to write; without it, the JSON is printed on the standard output')]
        ?string $filePath = null,
    ): int {
        if ($this->databaseModeRequirement->refuses($io, 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to export.')) {
            return Command::FAILURE;
        }

        $errorIo = $io->getErrorStyle();

        try {
            $exportedJson = ($this->mapConfigurationExporterProvider)()->exportAsJson();
        } catch (UnreadableConfigurationExportException $unreadableConfigurationExportException) {
            CommandOutput::writeListing($errorIo, $unreadableConfigurationExportException->unreadableObjectLabels);
            CommandOutput::writeErrorBlock($errorIo, sprintf(
                'Export refused: %d object(s) cannot be decrypted, nothing was written. Check GEOLOC_ENCRYPTION_KEY.',
                count($unreadableConfigurationExportException->unreadableObjectLabels),
            ));

            return Command::FAILURE;
        } catch (DatabaseException $databaseException) {
            CommandOutput::writeErrorLine($io, sprintf('Export refused: the base cannot be read (%s), nothing was written.', ThrowableLogDescriber::describe($databaseException)));

            return Command::FAILURE;
        }

        if (null === $filePath) {
            // Raw and at quiet level: the console formatter would alter a value holding "<info>", and -q would drop the JSON.
            $output->write($exportedJson, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
            $errorIo->warning(self::PLAINTEXT_WARNING);

            return Command::SUCCESS;
        }

        try {
            $this->ownerOnlyFileWriter->write($filePath, $exportedJson);
        } catch (IOException $ioException) {
            CommandOutput::writeErrorBlock($errorIo, $ioException->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Configuration exported to %s.', $filePath));
        $errorIo->warning(self::PLAINTEXT_WARNING);

        return Command::SUCCESS;
    }
}
