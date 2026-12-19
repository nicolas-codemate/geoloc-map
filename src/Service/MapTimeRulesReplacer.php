<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Entity\TimeRuleDefinition;
use App\Enum\TimeRuleMode;
use App\Repository\MapDefinitionRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;

final readonly class MapTimeRulesReplacer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MapDefinitionRepository $mapDefinitionRepository,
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
            $isVersionUnchanged = $this->mapDefinitionRepository->incrementTimeRulesVersionIfUnchanged($mapDefinitionId, $expectedTimeRulesVersion, $updatedAt);
            if (!$isVersionUnchanged) {
                return false;
            }

            $this->mapDefinitionRepository->deleteTimeRulesOfMap($mapDefinitionId);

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
