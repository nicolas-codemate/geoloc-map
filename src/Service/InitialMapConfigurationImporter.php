<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\InitialImportOutcome;
use App\Repository\MapDefinitionRepository;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * The import runs only on an empty base: once maps are stored, the base is the reference and GEOLOC_OBJECTS is ignored.
 */
final readonly class InitialMapConfigurationImporter
{
    /**
     * @param Closure(): MapConfigurationSourceInterface $jsonMapConfigurationSourceProvider
     */
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapDefinitionConverter $mapDefinitionConverter,
        private PivotMapConfigurationValidator $pivotMapConfigurationValidator,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[AutowireServiceClosure(JsonMapConfigurationSource::class)]
        private Closure $jsonMapConfigurationSourceProvider,
    ) {
    }

    public function importWhenDatabaseIsEmpty(): InitialImportOutcome
    {
        if ($this->mapDefinitionRepository->hasAnyMapDefinition()) {
            $this->logger->info('Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored');

            return InitialImportOutcome::DatabaseAlreadyHoldsMaps;
        }

        try {
            $pivotMapConfigurations = ($this->jsonMapConfigurationSourceProvider)()->findAll();
        } catch (EnvNotFoundException|RuntimeException $exception) {
            $this->logger->error(sprintf('Initial import aborted: GEOLOC_OBJECTS cannot be read: %s', $exception->getMessage()));

            return InitialImportOutcome::UnreadableConfiguration;
        }

        if ([] === $pivotMapConfigurations) {
            $this->logger->info('Initial import skipped: GEOLOC_OBJECTS holds no map');

            return InitialImportOutcome::NothingToImport;
        }

        $validationResult = $this->pivotMapConfigurationValidator->validate($pivotMapConfigurations);

        foreach ($validationResult->warnings as $warning) {
            $this->logger->warning(sprintf('Initial import: %s', $warning));
        }

        if ([] !== $validationResult->errors) {
            foreach ($validationResult->errors as $error) {
                $this->logger->error(sprintf('Initial import: %s', $error));
            }
            $this->logger->error('Initial import aborted: no map was imported');

            return InitialImportOutcome::InvalidConfiguration;
        }

        $acceptedMapConfigurations = $validationResult->acceptedMapConfigurations;
        if ([] === $acceptedMapConfigurations) {
            $this->logger->info('Initial import skipped: GEOLOC_OBJECTS holds no valid map');

            return InitialImportOutcome::NothingToImport;
        }

        $importedAt = $this->clock->now();
        $this->entityManager->wrapInTransaction(function () use ($acceptedMapConfigurations, $importedAt): void {
            foreach ($acceptedMapConfigurations as $acceptedMapConfiguration) {
                $this->entityManager->persist($this->mapDefinitionConverter->toMapDefinition($acceptedMapConfiguration, $importedAt));
            }
        });

        $this->logger->info(sprintf('Initial import done: %d maps imported from GEOLOC_OBJECTS', count($acceptedMapConfigurations)));

        return InitialImportOutcome::Imported;
    }
}
