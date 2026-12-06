<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<MapDefinition>
 */
class MapDefinitionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MapDefinition::class);
    }

    public function findOneWithTimeRulesAndGeolocatedObjectsByName(string $mapName): ?MapDefinition
    {
        /** @var MapDefinition|null $mapDefinition */
        $mapDefinition = $this->createQueryBuilderWithTimeRulesAndGeolocatedObjects()
            ->where('mapDefinition.name = :mapName')
            ->setParameter('mapName', $mapName)
            ->getQuery()
            ->getOneOrNullResult();

        return $mapDefinition;
    }

    /**
     * @return list<MapDefinition>
     */
    public function findAllWithTimeRulesAndGeolocatedObjects(): array
    {
        /** @var list<MapDefinition> $mapDefinitions */
        $mapDefinitions = $this->createQueryBuilderWithTimeRulesAndGeolocatedObjects()
            ->orderBy('mapDefinition.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $mapDefinitions;
    }

    public function findOneWithTimeRulesByName(string $mapName): ?MapDefinition
    {
        /** @var MapDefinition|null $mapDefinition */
        $mapDefinition = $this->createQueryBuilderWithTimeRules()
            ->where('mapDefinition.name = :mapName')
            ->setParameter('mapName', $mapName)
            ->getQuery()
            ->getOneOrNullResult();

        return $mapDefinition;
    }

    /**
     * @return list<MapDefinition>
     */
    public function findAllWithTimeRules(): array
    {
        /** @var list<MapDefinition> $mapDefinitions */
        $mapDefinitions = $this->createQueryBuilderWithTimeRules()
            ->orderBy('mapDefinition.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $mapDefinitions;
    }

    /**
     * Never selects the query parameters, so it reads even when they cannot be decrypted.
     *
     * @return list<array{id: int, position: int, name: string}>
     */
    public function findGeolocatedObjectSummariesOfMap(MapDefinition $mapDefinition): array
    {
        /** @var list<array{id: int, position: int, name: string}> $geolocatedObjectSummaries */
        $geolocatedObjectSummaries = $this->getEntityManager()->createQueryBuilder()
            ->select('geolocatedObject.id', 'geolocatedObject.position', 'geolocatedObject.name')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->where('geolocatedObject.mapDefinition = :mapDefinition')
            ->setParameter('mapDefinition', $mapDefinition)
            ->orderBy('geolocatedObject.position', SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return $geolocatedObjectSummaries;
    }

    public function findGeolocatedObject(int $geolocatedObjectId): ?GeolocatedObjectDefinition
    {
        return $this->getEntityManager()->find(GeolocatedObjectDefinition::class, $geolocatedObjectId);
    }

    public function hasAnyMapDefinition(): bool
    {
        $firstMapDefinitionId = $this->createQueryBuilder('mapDefinition')
            ->select('mapDefinition.id')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $firstMapDefinitionId;
    }

    public function existsMapNamedIgnoringCase(string $mapName, ?int $excludedMapDefinitionId): bool
    {
        $queryBuilder = $this->createQueryBuilder('mapDefinition')
            ->select('mapDefinition.id')
            ->where('LOWER(mapDefinition.name) = LOWER(:mapName)')
            ->setParameter('mapName', $mapName)
            ->setMaxResults(1);

        if (null !== $excludedMapDefinitionId) {
            $queryBuilder
                ->andWhere('mapDefinition.id != :excludedMapDefinitionId')
                ->setParameter('excludedMapDefinitionId', $excludedMapDefinitionId);
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
    }

    private function createQueryBuilderWithTimeRulesAndGeolocatedObjects(): QueryBuilder
    {
        return $this->createQueryBuilder('mapDefinition')
            ->addSelect('timeRule', 'geolocatedObject')
            ->leftJoin('mapDefinition.timeRules', 'timeRule')
            ->leftJoin('mapDefinition.geolocatedObjects', 'geolocatedObject');
    }

    private function createQueryBuilderWithTimeRules(): QueryBuilder
    {
        return $this->createQueryBuilder('mapDefinition')
            ->addSelect('timeRule')
            ->leftJoin('mapDefinition.timeRules', 'timeRule');
    }
}
