<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\ManualClosure;
use App\Model\StoredMapPivot;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use Psr\Log\LoggerInterface;

final readonly class DatabaseMapConfigurationSource implements MapConfigurationSourceInterface
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapManualClosureRepository $mapManualClosureRepository,
        private StoredMapPivotReader $storedMapPivotReader,
        private LoggerInterface $logger,
    ) {
    }

    public function findByMapName(string $mapName): ?array
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneWithTimeRulesByName($mapName);
        if (null === $mapDefinition) {
            return null;
        }

        return $this->readAndLogUnreadableObjects($this->storedMapPivotReader->read($mapDefinition));
    }

    public function findAll(): array
    {
        return array_map($this->readAndLogUnreadableObjects(...), $this->storedMapPivotReader->readAll());
    }

    public function hasMapNamed(string $mapName): bool
    {
        return $this->mapDefinitionRepository->count(['name' => $mapName]) > 0;
    }

    public function findManualClosureByMapName(string $mapName): ?ManualClosure
    {
        return $this->mapManualClosureRepository->findManualClosureByMapName($mapName);
    }

    public function findSourceRevisionsByMapName(string $mapName): array
    {
        return $this->mapDefinitionRepository->findGeolocatedObjectSourceRevisionsByNameOfMap($mapName);
    }

    public function isFrozenUntilRestart(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function readAndLogUnreadableObjects(StoredMapPivot $storedMapPivot): array
    {
        foreach ($storedMapPivot->unreadableGeolocatedObjects as $unreadableGeolocatedObject) {
            $this->logger->error(sprintf(
                'Geolocated object "%s" (position %d) of map "%s" cannot be decrypted and is skipped: %s Check GEOLOC_ENCRYPTION_KEY.',
                $unreadableGeolocatedObject->name,
                $unreadableGeolocatedObject->position,
                $storedMapPivot->mapName,
                $unreadableGeolocatedObject->failureReason,
            ));
        }

        return $storedMapPivot->pivotMapConfiguration;
    }
}
