<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\InitialImportOutcome;
use App\Service\InitialMapConfigurationImporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Always exits with success: a refused or unreadable GEOLOC_OBJECTS leaves the base empty and must not stop the container.
 */
#[AsCommand(name: 'app:configuration:import-initial', description: 'Imports GEOLOC_OBJECTS into an empty configuration database')]
final readonly class ImportInitialMapConfigurationCommand
{
    public function __construct(
        private InitialMapConfigurationImporter $initialMapConfigurationImporter,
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

        return Command::SUCCESS;
    }
}
