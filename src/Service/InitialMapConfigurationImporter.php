<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\InitialImportOutcome;
use App\Exception\StaleConfigurationImportException;
use App\Repository\MapDefinitionRepository;
use App\Security\ThrowableLogDescriber;
use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * The import runs only on an empty base: once maps are stored, the base is the reference and GEOLOC_OBJECTS is ignored.
 */
final readonly class InitialMapConfigurationImporter
{
    /**
     * @param Closure(): RawMapConfigurationReaderInterface $jsonMapConfigurationSourceProvider
     */
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapConfigurationImporter $mapConfigurationImporter,
        private LoggerInterface $logger,
        #[AutowireServiceClosure(JsonMapConfigurationSource::class)]
        private Closure $jsonMapConfigurationSourceProvider,
    ) {
    }

    public function importWhenDatabaseIsEmpty(): InitialImportOutcome
    {
        // Taken before the emptiness check, so maps stored from then on make the replacement fail instead of being deleted.
        $emptyBaseFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();

        if ($this->mapDefinitionRepository->hasAnyMapDefinition()) {
            $this->logger->info('Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored');

            return InitialImportOutcome::DatabaseAlreadyHoldsMaps;
        }

        try {
            $decodedConfiguration = ($this->jsonMapConfigurationSourceProvider)()->readDecodedConfiguration();
        } catch (EnvNotFoundException|RuntimeException $exception) {
            $this->logger->error(sprintf('Initial import aborted: GEOLOC_OBJECTS cannot be read: %s', ThrowableLogDescriber::describe($exception)));

            return InitialImportOutcome::UnreadableConfiguration;
        }

        if ([] === $decodedConfiguration) {
            $this->logger->info('Initial import skipped: GEOLOC_OBJECTS holds no map to import');

            return InitialImportOutcome::NothingToImport;
        }

        $importAnalysis = $this->mapConfigurationImporter->analyseDecodedConfiguration($decodedConfiguration);

        foreach ($importAnalysis->warnings as $warning) {
            $this->logger->warning(sprintf('Initial import: %s', $warning));
        }

        if ($importAnalysis->hasErrors()) {
            foreach ($importAnalysis->errors as $error) {
                $this->logger->error(sprintf('Initial import: %s', $error));
            }
            $this->logger->error('Initial import aborted: no map was imported');

            return InitialImportOutcome::InvalidConfiguration;
        }

        try {
            $this->mapConfigurationImporter->replaceConfiguration($importAnalysis, $emptyBaseFingerprint);
        } catch (StaleConfigurationImportException) {
            $this->logger->info('Initial import skipped: maps were stored during the import, GEOLOC_OBJECTS is ignored');

            return InitialImportOutcome::DatabaseAlreadyHoldsMaps;
        }

        $this->logger->info(sprintf(
            'Initial import done: %d maps imported from GEOLOC_OBJECTS',
            count($importAnalysis->normalizedMapConfigurations),
        ));

        return InitialImportOutcome::Imported;
    }
}
