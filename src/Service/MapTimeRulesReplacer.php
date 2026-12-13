<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Entity\TimeRuleDefinition;
use App\Enum\TimeRuleMode;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;

final readonly class MapTimeRulesReplacer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Refreshes the map loaded in the entity manager because the backup recorder exports through it after the commit and must not read the old rules.
     *
     * @param list<array{days: list<string>, mode: TimeRuleMode, timeSlots: list<array{startTime: string, endTime: string}>}> $timeRuleValues
     *
     * @return bool false when the time rules version of the map is not the expected one
     */
    public function replaceTimeRulesIfUnchanged(int $mapDefinitionId, int $expectedTimeRulesVersion, array $timeRuleValues, DateTimeImmutable $updatedAt): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($mapDefinitionId, $expectedTimeRulesVersion, $timeRuleValues, $updatedAt): bool {
            $updatedMapCount = $this->entityManager->createQueryBuilder()
                ->update(MapDefinition::class, 'mapDefinition')
                ->set('mapDefinition.timeRulesVersion', 'mapDefinition.timeRulesVersion + 1')
                ->set('mapDefinition.updatedAt', ':updatedAt')
                ->where('mapDefinition.id = :mapDefinitionId')
                ->andWhere('mapDefinition.timeRulesVersion = :expectedTimeRulesVersion')
                ->setParameter('updatedAt', $updatedAt, Types::DATETIME_IMMUTABLE)
                ->setParameter('mapDefinitionId', $mapDefinitionId)
                ->setParameter('expectedTimeRulesVersion', $expectedTimeRulesVersion)
                ->getQuery()
                ->execute();

            if (1 !== $updatedMapCount) {
                return false;
            }

            $this->entityManager->createQueryBuilder()
                ->delete(TimeRuleDefinition::class, 'timeRule')
                ->where('timeRule.mapDefinition = :mapDefinitionId')
                ->setParameter('mapDefinitionId', $mapDefinitionId)
                ->getQuery()
                ->execute();

            $this->detachOldTimeRulesAndRefreshLoadedMap($mapDefinitionId);

            $mapDefinitionReference = $this->entityManager->getReference(MapDefinition::class, $mapDefinitionId);
            assert($mapDefinitionReference instanceof MapDefinition, 'the map exists: the version update above changed its row');
            foreach ($timeRuleValues as $position => $timeRuleValue) {
                $this->entityManager->persist(new TimeRuleDefinition(
                    $mapDefinitionReference,
                    $position,
                    $timeRuleValue['days'],
                    $timeRuleValue['mode'],
                    $timeRuleValue['timeSlots'],
                ));
            }

            return true;
        });
    }

    private function detachOldTimeRulesAndRefreshLoadedMap(int $mapDefinitionId): void
    {
        $loadedMapDefinition = $this->entityManager->getUnitOfWork()->tryGetById($mapDefinitionId, MapDefinition::class);
        if (!$loadedMapDefinition instanceof MapDefinition) {
            return;
        }

        $oldTimeRules = $loadedMapDefinition->getTimeRules();
        if ($oldTimeRules instanceof PersistentCollection && $oldTimeRules->isInitialized()) {
            foreach ($oldTimeRules as $oldTimeRule) {
                $this->entityManager->detach($oldTimeRule);
            }
        }

        $this->entityManager->refresh($loadedMapDefinition);
    }
}
