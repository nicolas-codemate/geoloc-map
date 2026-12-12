<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Entity\TimeRuleDefinition;
use App\Model\ManualClosure;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<MapDefinition>
 */
class MapDefinitionRepository extends ServiceEntityRepository
{
    private const array CONFIGURATION_ENTITY_CLASSES = [MapDefinition::class, TimeRuleDefinition::class, GeolocatedObjectDefinition::class];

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
     * @return list<array{id: int, position: int, name: string, sandboxEnabled: bool}>
     */
    public function findGeolocatedObjectSummariesOfMap(MapDefinition $mapDefinition): array
    {
        /** @var list<array{id: int, position: int, name: string, sandboxEnabled: bool}> $geolocatedObjectSummaries */
        $geolocatedObjectSummaries = $this->getEntityManager()->createQueryBuilder()
            ->select('geolocatedObject.id', 'geolocatedObject.position', 'geolocatedObject.name', 'geolocatedObject.sandboxEnabled')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->where('geolocatedObject.mapDefinition = :mapDefinition')
            ->setParameter('mapDefinition', $mapDefinition)
            ->orderBy('geolocatedObject.position', SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return $geolocatedObjectSummaries;
    }

    /**
     * Never selects the query parameters, so it reads even when they cannot be decrypted.
     *
     * @return list<string> object names in display order
     */
    public function findGeolocatedObjectNamesOfMap(int $mapDefinitionId): array
    {
        /** @var list<string> $geolocatedObjectNames */
        $geolocatedObjectNames = $this->getEntityManager()->createQueryBuilder()
            ->select('geolocatedObject.name')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->where('IDENTITY(geolocatedObject.mapDefinition) = :mapDefinitionId')
            ->setParameter('mapDefinitionId', $mapDefinitionId)
            ->orderBy('geolocatedObject.position', SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult();

        return $geolocatedObjectNames;
    }

    /**
     * Never selects the query parameters, so it reads even when they cannot be decrypted.
     *
     * @return array<int, list<string>> object names in display order, keyed by map id
     */
    public function findGeolocatedObjectNamesByMapDefinitionId(): array
    {
        /** @var list<array{mapDefinitionId: int|string, name: string}> $geolocatedObjectRows */
        $geolocatedObjectRows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(geolocatedObject.mapDefinition) AS mapDefinitionId', 'geolocatedObject.name')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->orderBy('geolocatedObject.position', SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $objectNamesByMapDefinitionId = [];
        foreach ($geolocatedObjectRows as $geolocatedObjectRow) {
            $objectNamesByMapDefinitionId[(int) $geolocatedObjectRow['mapDefinitionId']][] = $geolocatedObjectRow['name'];
        }

        return $objectNamesByMapDefinitionId;
    }

    /**
     * Matches the name case-sensitively, like the public address of the map. Selects no encrypted column.
     */
    public function findManualClosureByMapName(string $mapName): ?ManualClosure
    {
        /** @var array{manualClosureStartedAt: DateTimeImmutable|null, manualClosureReopensAt: DateTimeImmutable|null}|null $closureRow */
        $closureRow = $this->createQueryBuilder('mapDefinition')
            ->select('mapDefinition.manualClosureStartedAt', 'mapDefinition.manualClosureReopensAt')
            ->where('mapDefinition.name = :mapName')
            ->setParameter('mapName', $mapName)
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);

        if (null === $closureRow || null === $closureRow['manualClosureStartedAt']) {
            return null;
        }

        return new ManualClosure($closureRow['manualClosureStartedAt'], $closureRow['manualClosureReopensAt']);
    }

    /**
     * Selects no encrypted column, so no object is decrypted.
     *
     * @return array<string, ManualClosure> keyed by map name
     */
    public function findManualClosuresKeyedByMapName(): array
    {
        /** @var list<array{name: string, manualClosureStartedAt: DateTimeImmutable, manualClosureReopensAt: DateTimeImmutable|null}> $closureRows */
        $closureRows = $this->createQueryBuilder('mapDefinition')
            ->select('mapDefinition.name', 'mapDefinition.manualClosureStartedAt', 'mapDefinition.manualClosureReopensAt')
            ->where('mapDefinition.manualClosureStartedAt IS NOT NULL')
            ->getQuery()
            ->getArrayResult();

        $manualClosuresByMapName = [];
        foreach ($closureRows as $closureRow) {
            $manualClosuresByMapName[$closureRow['name']] = new ManualClosure($closureRow['manualClosureStartedAt'], $closureRow['manualClosureReopensAt']);
        }

        return $manualClosuresByMapName;
    }

    public function findNextGeolocatedObjectPosition(MapDefinition $mapDefinition): int
    {
        $highestPosition = $this->getEntityManager()->createQueryBuilder()
            ->select('MAX(geolocatedObject.position)')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->where('geolocatedObject.mapDefinition = :mapDefinition')
            ->setParameter('mapDefinition', $mapDefinition)
            ->getQuery()
            ->getSingleScalarResult();

        return GeolocatedObjectDefinition::positionAfter(null === $highestPosition ? null : (int) $highestPosition);
    }

    /**
     * Compares in PHP because SQLite LOWER() folds ASCII letters only: « Élodie » and « élodie » would differ.
     */
    public function existsGeolocatedObjectNamedInMapIgnoringCase(int $mapDefinitionId, string $geolocatedObjectName, ?int $excludedGeolocatedObjectId): bool
    {
        $queryBuilder = $this->getEntityManager()->createQueryBuilder()
            ->select('geolocatedObject.name')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->where('IDENTITY(geolocatedObject.mapDefinition) = :mapDefinitionId')
            ->setParameter('mapDefinitionId', $mapDefinitionId);

        if (null !== $excludedGeolocatedObjectId) {
            $queryBuilder
                ->andWhere('geolocatedObject.id != :excludedGeolocatedObjectId')
                ->setParameter('excludedGeolocatedObjectId', $excludedGeolocatedObjectId);
        }

        /** @var list<string> $otherGeolocatedObjectNames */
        $otherGeolocatedObjectNames = $queryBuilder->getQuery()->getSingleColumnResult();
        $lowercasedGeolocatedObjectName = mb_strtolower($geolocatedObjectName);

        foreach ($otherGeolocatedObjectNames as $otherGeolocatedObjectName) {
            if (mb_strtolower($otherGeolocatedObjectName) === $lowercasedGeolocatedObjectName) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hydrates the object and its map, so it decrypts its query parameters and fails when they cannot be decrypted.
     */
    public function findGeolocatedObjectOfMap(int $mapDefinitionId, int $geolocatedObjectId): ?GeolocatedObjectDefinition
    {
        $queryBuilder = $this->getEntityManager()->createQueryBuilder()
            ->select('geolocatedObject', 'mapDefinition')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->innerJoin('geolocatedObject.mapDefinition', 'mapDefinition');

        /** @var GeolocatedObjectDefinition|null $geolocatedObject */
        $geolocatedObject = $this->restrictToGeolocatedObjectOfMap($queryBuilder, $mapDefinitionId, $geolocatedObjectId)
            ->getQuery()
            ->getOneOrNullResult();

        return $geolocatedObject;
    }

    /**
     * Never selects the query parameters, so it reads even when they cannot be decrypted.
     *
     * @return array{id: int, name: string}|null
     */
    public function findGeolocatedObjectSummaryOfMap(int $mapDefinitionId, int $geolocatedObjectId): ?array
    {
        $queryBuilder = $this->getEntityManager()->createQueryBuilder()
            ->select('geolocatedObject.id', 'geolocatedObject.name')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject');

        /** @var array{id: int, name: string}|null $geolocatedObjectSummary */
        $geolocatedObjectSummary = $this->restrictToGeolocatedObjectOfMap($queryBuilder, $mapDefinitionId, $geolocatedObjectId)
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);

        return $geolocatedObjectSummary;
    }

    /**
     * Deletes by id without loading the object, so its encrypted query parameters are never read.
     */
    public function deleteGeolocatedObjectOfMap(int $mapDefinitionId, int $geolocatedObjectId): void
    {
        $queryBuilder = $this->getEntityManager()->createQueryBuilder()
            ->delete(GeolocatedObjectDefinition::class, 'geolocatedObject');

        $this->restrictToGeolocatedObjectOfMap($queryBuilder, $mapDefinitionId, $geolocatedObjectId)
            ->getQuery()
            ->execute();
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

    /**
     * Counts through subqueries, so no geolocated object is hydrated and an object that cannot be decrypted does not break the list.
     *
     * @return list<array{id: int, name: string, timeRuleCount: int, geolocatedObjectCount: int}>
     */
    public function findMapSummaries(): array
    {
        /** @var list<array{id: int, name: string, timeRuleCount: int|string, geolocatedObjectCount: int|string}> $rawSummaries */
        $rawSummaries = $this->createMapSummaryQueryBuilder()
            ->orderBy('mapDefinition.name', SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_map($this->castMapSummaryCounts(...), $rawSummaries);
    }

    /**
     * @return array{id: int, name: string, timeRuleCount: int, geolocatedObjectCount: int}|null
     */
    public function findMapSummary(int $mapDefinitionId): ?array
    {
        return $this->findOneMapSummary(
            $this->createMapSummaryQueryBuilder()
                ->where('mapDefinition.id = :mapDefinitionId')
                ->setParameter('mapDefinitionId', $mapDefinitionId),
        );
    }

    /**
     * Matches the name case-sensitively, like the public address of the map.
     *
     * @return array{id: int, name: string, timeRuleCount: int, geolocatedObjectCount: int}|null
     */
    public function findMapSummaryByName(string $mapName): ?array
    {
        return $this->findOneMapSummary(
            $this->createMapSummaryQueryBuilder()
                ->where('mapDefinition.name = :mapName')
                ->setParameter('mapName', $mapName),
        );
    }

    /**
     * Deletes by id without loading the map, so the encrypted columns of its objects are never read; the database cascades to its rules and objects.
     */
    public function deleteMapDefinition(int $mapDefinitionId): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(MapDefinition::class, 'mapDefinition')
            ->where('mapDefinition.id = :mapDefinitionId')
            ->setParameter('mapDefinitionId', $mapDefinitionId)
            ->getQuery()
            ->execute();
    }

    /**
     * Deletes without loading any map, so the encrypted columns of the objects are never read; the database cascades to the rules and objects.
     */
    public function deleteAllMapDefinitions(): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(MapDefinition::class, 'mapDefinition')
            ->getQuery()
            ->execute();
    }

    /**
     * Reads the encrypted column as stored and never decrypts it, so a base whose objects cannot be decrypted still has a fingerprint.
     * Leaves out the manual closure of the maps: it is an operating state, not part of the configuration.
     */
    public function computeConfigurationFingerprint(): string
    {
        $entityManager = $this->getEntityManager();
        $connection = $entityManager->getConnection();
        $rowsByTableName = [];

        foreach (self::CONFIGURATION_ENTITY_CLASSES as $entityClass) {
            $tableName = $entityManager->getClassMetadata($entityClass)->getTableName();
            $rowsByTableName[$tableName] = $connection->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY id', $tableName));
        }

        $mapDefinitionMetadata = $entityManager->getClassMetadata(MapDefinition::class);
        $manualClosureColumnNames = array_flip([
            $mapDefinitionMetadata->getColumnName('manualClosureStartedAt'),
            $mapDefinitionMetadata->getColumnName('manualClosureReopensAt'),
        ]);
        $rowsByTableName[$mapDefinitionMetadata->getTableName()] = array_map(
            static fn(array $mapDefinitionRow): array => array_diff_key($mapDefinitionRow, $manualClosureColumnNames),
            $rowsByTableName[$mapDefinitionMetadata->getTableName()],
        );

        return hash('sha256', serialize($rowsByTableName));
    }

    private function createMapSummaryQueryBuilder(): QueryBuilder
    {
        $entityManager = $this->getEntityManager();
        $timeRuleCountQuery = $entityManager->createQueryBuilder()
            ->select('COUNT(timeRule.id)')
            ->from(TimeRuleDefinition::class, 'timeRule')
            ->where('timeRule.mapDefinition = mapDefinition')
            ->getDQL();
        $geolocatedObjectCountQuery = $entityManager->createQueryBuilder()
            ->select('COUNT(geolocatedObject.id)')
            ->from(GeolocatedObjectDefinition::class, 'geolocatedObject')
            ->where('geolocatedObject.mapDefinition = mapDefinition')
            ->getDQL();

        return $this->createQueryBuilder('mapDefinition')
            ->select('mapDefinition.id', 'mapDefinition.name')
            ->addSelect(sprintf('(%s) AS timeRuleCount', $timeRuleCountQuery))
            ->addSelect(sprintf('(%s) AS geolocatedObjectCount', $geolocatedObjectCountQuery));
    }

    /**
     * @return array{id: int, name: string, timeRuleCount: int, geolocatedObjectCount: int}|null
     */
    private function findOneMapSummary(QueryBuilder $mapSummaryQueryBuilder): ?array
    {
        /** @var array{id: int, name: string, timeRuleCount: int|string, geolocatedObjectCount: int|string}|null $rawSummary */
        $rawSummary = $mapSummaryQueryBuilder
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);

        if (null === $rawSummary) {
            return null;
        }

        return $this->castMapSummaryCounts($rawSummary);
    }

    /**
     * @param array{id: int, name: string, timeRuleCount: int|string, geolocatedObjectCount: int|string} $rawSummary
     *
     * @return array{id: int, name: string, timeRuleCount: int, geolocatedObjectCount: int}
     */
    private function castMapSummaryCounts(array $rawSummary): array
    {
        return [
            'id' => $rawSummary['id'],
            'name' => $rawSummary['name'],
            'timeRuleCount' => (int) $rawSummary['timeRuleCount'],
            'geolocatedObjectCount' => (int) $rawSummary['geolocatedObjectCount'],
        ];
    }

    private function restrictToGeolocatedObjectOfMap(QueryBuilder $queryBuilder, int $mapDefinitionId, int $geolocatedObjectId): QueryBuilder
    {
        return $queryBuilder
            ->andWhere('geolocatedObject.id = :geolocatedObjectId')
            ->andWhere('IDENTITY(geolocatedObject.mapDefinition) = :mapDefinitionId')
            ->setParameter('geolocatedObjectId', $geolocatedObjectId)
            ->setParameter('mapDefinitionId', $mapDefinitionId);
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
