<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\InitialImportStatus;
use App\Exception\StaleConfigurationImportException;
use App\Repository\MapDefinitionRepository;
use App\Security\ThrowableLogDescriber;
use Closure;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * The import runs only on an empty base: once maps are stored, the base is the reference and GEOLOC_OBJECTS is ignored.
 */
#[WithMonologChannel('configuration_backup')]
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

    public function importWhenDatabaseIsEmpty(): InitialImportStatus
    {
        // Taken before the emptiness check, so maps stored from then on make the replacement fail instead of being deleted.
        $emptyBaseFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();

        if ($this->mapDefinitionRepository->hasAnyMapDefinition()) {
            $this->logger->info('Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored');

            return InitialImportStatus::DatabaseAlreadyHoldsMaps;
        }

        try {
            $decodedConfiguration = ($this->jsonMapConfigurationSourceProvider)()->readDecodedConfiguration();
        } catch (EnvNotFoundException|RuntimeException $exception) {
            $this->logger->error(sprintf('Initial import aborted: GEOLOC_OBJECTS cannot be read: %s', ThrowableLogDescriber::describe($exception)));

            return InitialImportStatus::UnreadableConfiguration;
        }

        if ([] === $decodedConfiguration) {
            $this->logger->info('Initial import skipped: GEOLOC_OBJECTS holds no map to import');

            return InitialImportStatus::NothingToImport;
        }

        $importAnalysisResult = $this->mapConfigurationImporter->analyseDecodedConfiguration($decodedConfiguration);

        foreach ($importAnalysisResult->warnings as $warning) {
            $this->logger->warning(sprintf('Initial import: configuration warning: %s', $warning));
        }

        if ($importAnalysisResult->hasErrors()) {
            foreach ($importAnalysisResult->errors as $error) {
                $this->logger->error(sprintf('Initial import: configuration error: %s', $error));
            }
            $this->logger->error('Initial import aborted: no map was imported');

            return InitialImportStatus::InvalidConfiguration;
        }

        try {
            $this->mapConfigurationImporter->replaceConfiguration($importAnalysisResult, $emptyBaseFingerprint);
        } catch (StaleConfigurationImportException) {
            $this->logger->info('Initial import skipped: maps were stored during the import, GEOLOC_OBJECTS is ignored');

            return InitialImportStatus::DatabaseAlreadyHoldsMaps;
        }

        $this->logger->info(sprintf(
            'Initial import done: %d maps imported from GEOLOC_OBJECTS',
            count($importAnalysisResult->normalizedMapConfigurations),
        ));

        return InitialImportStatus::Imported;
    }
}
