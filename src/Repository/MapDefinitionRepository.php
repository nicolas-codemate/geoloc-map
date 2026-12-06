<?php

declare(strict_types=1);

namespace App\Repository;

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
            ->orderBy('timeRule.position', SortDirection::Ascending)
            ->addOrderBy('geolocatedObject.position', SortDirection::Ascending)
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
            ->addOrderBy('timeRule.position', SortDirection::Ascending)
            ->addOrderBy('geolocatedObject.position', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $mapDefinitions;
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

    private function createQueryBuilderWithTimeRulesAndGeolocatedObjects(): QueryBuilder
    {
        return $this->createQueryBuilder('mapDefinition')
            ->addSelect('timeRule', 'geolocatedObject')
            ->leftJoin('mapDefinition.timeRules', 'timeRule')
            ->leftJoin('mapDefinition.geolocatedObjects', 'geolocatedObject');
    }
}
