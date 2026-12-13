<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MapDefinition;
use App\Entity\MapManualClosure;
use App\Model\ManualClosure;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Every read selects the instants as scalars, so they go through the Doctrine type and come back in the default zone.
 *
 * @extends ServiceEntityRepository<MapManualClosure>
 */
class MapManualClosureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MapManualClosure::class);
    }

    /**
     * Matches the name case-sensitively, like the public address of the map.
     */
    public function findManualClosureByMapName(string $mapName): ?ManualClosure
    {
        /** @var array{startedAt: DateTimeImmutable, reopensAt: DateTimeImmutable|null}|null $closureRow */
        $closureRow = $this->createQueryBuilder('manualClosure')
            ->select('manualClosure.startedAt', 'manualClosure.reopensAt')
            ->where('manualClosure.mapName = :mapName')
            ->setParameter('mapName', $mapName)
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);

        if (null === $closureRow) {
            return null;
        }

        return new ManualClosure($closureRow['startedAt'], $closureRow['reopensAt']);
    }

    /**
     * @return array<string, ManualClosure> keyed by map name
     */
    public function findManualClosuresKeyedByMapName(): array
    {
        /** @var list<array{mapName: string, startedAt: DateTimeImmutable, reopensAt: DateTimeImmutable|null}> $closureRows */
        $closureRows = $this->createQueryBuilder('manualClosure')
            ->select('manualClosure.mapName', 'manualClosure.startedAt', 'manualClosure.reopensAt')
            ->getQuery()
            ->getArrayResult();

        $manualClosuresByMapName = [];
        foreach ($closureRows as $closureRow) {
            $manualClosuresByMapName[$closureRow['mapName']] = new ManualClosure($closureRow['startedAt'], $closureRow['reopensAt']);
        }

        return $manualClosuresByMapName;
    }

    public function moveManualClosureToMapName(string $previousMapName, string $newMapName): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(MapManualClosure::class, 'manualClosure')
            ->set('manualClosure.mapName', ':newMapName')
            ->where('manualClosure.mapName = :previousMapName')
            ->setParameter('newMapName', $newMapName)
            ->setParameter('previousMapName', $previousMapName)
            ->getQuery()
            ->execute();
    }

    public function deleteManualClosureOfMap(string $mapName): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(MapManualClosure::class, 'manualClosure')
            ->where('manualClosure.mapName = :mapName')
            ->setParameter('mapName', $mapName)
            ->getQuery()
            ->execute();
    }

    public function deleteManualClosuresOfMissingMaps(): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(MapManualClosure::class, 'manualClosure')
            ->where(sprintf('manualClosure.mapName NOT IN (SELECT mapDefinition.name FROM %s mapDefinition)', MapDefinition::class))
            ->getQuery()
            ->execute();
    }
}
