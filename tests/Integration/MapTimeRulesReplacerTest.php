<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\MapDefinition;
use App\Entity\TimeRuleDefinition;
use App\Enum\TimeRuleMode;
use App\Repository\MapDefinitionRepository;
use App\Service\MapTimeRulesReplacer;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class MapTimeRulesReplacerTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private EntityManagerInterface $firstEntityManager;

    private EntityManagerInterface $secondEntityManager;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_van',
            'time_ranges' => [
                ['days' => ['Monday'], 'startTime' => 'open'],
                ['days' => ['Tuesday'], 'startTime' => 'closed'],
            ],
        ]]);

        $this->firstEntityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->secondEntityManager = new EntityManager(
            DriverManager::getConnection($this->firstEntityManager->getConnection()->getParams()),
            $this->firstEntityManager->getConfiguration(),
        );
    }

    protected function tearDown(): void
    {
        $this->secondEntityManager->close();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testTwoSavesMadeFromTheSameVersionKeepOnlyTheFirstOne(): void
    {
        $mapId = $this->fetchMapId('delivery_van');
        $this->loadMapWithItsTimeRules($this->firstEntityManager, $mapId);
        $this->loadMapWithItsTimeRules($this->secondEntityManager, $mapId);
        $firstSaveRules = [
            ['days' => ['Sunday'], 'mode' => TimeRuleMode::OpenAllDay, 'timeSlots' => []],
            ['days' => ['labor_day'], 'mode' => TimeRuleMode::ClosedAllDay, 'timeSlots' => []],
        ];
        $secondSaveRules = [
            ['days' => ['Saturday'], 'mode' => TimeRuleMode::ClosedAllDay, 'timeSlots' => []],
            ['days' => ['Friday'], 'mode' => TimeRuleMode::ClosedAllDay, 'timeSlots' => []],
        ];

        $isFirstSaveApplied = $this->createReplacerOn($this->firstEntityManager)->replaceTimeRulesIfUnchanged($mapId, 1, $firstSaveRules, new DateTimeImmutable('2026-12-08 09:00:00'));
        $isSecondSaveApplied = $this->createReplacerOn($this->secondEntityManager)->replaceTimeRulesIfUnchanged($mapId, 1, $secondSaveRules, new DateTimeImmutable('2026-12-08 09:00:01'));

        $this->assertTrue($isFirstSaveApplied);
        $this->assertFalse($isSecondSaveApplied);
        $this->assertSame(['["Sunday"]', '["labor_day"]'], $this->getDatabaseConnection()->fetchFirstColumn('SELECT days FROM time_rule_definition ORDER BY position'));
        $this->assertSame([0, 1], array_map(intval(...), $this->getDatabaseConnection()->fetchFirstColumn('SELECT position FROM time_rule_definition ORDER BY position')));
        $this->assertSame(2, (int) $this->getDatabaseConnection()->fetchOne('SELECT time_rules_version FROM map_definition'));
        $this->assertSame('2026-12-08 09:00:00', $this->getDatabaseConnection()->fetchOne('SELECT updated_at FROM map_definition'));
    }

    public function testSaveExpectingAVersionAboveTheStoredOneIsRefused(): void
    {
        $mapId = $this->fetchMapId('delivery_van');

        $isApplied = $this->createReplacerOn($this->firstEntityManager)->replaceTimeRulesIfUnchanged(
            $mapId,
            2,
            [['days' => ['Sunday'], 'mode' => TimeRuleMode::OpenAllDay, 'timeSlots' => []]],
            new DateTimeImmutable('2026-12-08 09:00:00'),
        );

        $this->assertFalse($isApplied);
        $this->assertSame(['["Monday"]', '["Tuesday"]'], $this->getDatabaseConnection()->fetchFirstColumn('SELECT days FROM time_rule_definition ORDER BY position'));
        $this->assertSame(1, (int) $this->getDatabaseConnection()->fetchOne('SELECT time_rules_version FROM map_definition'));
    }

    public function testSaveLeavesTheTimeRulesAndTheVersionOfAnotherMapUnchanged(): void
    {
        $this->storeMapConfigurations([[
            'mapName' => 'bike_fleet',
            'time_ranges' => [['days' => ['Wednesday'], 'startTime' => 'open']],
        ]]);
        $bikeFleetMapId = $this->fetchMapId('bike_fleet');

        $isApplied = $this->createReplacerOn($this->firstEntityManager)->replaceTimeRulesIfUnchanged(
            $this->fetchMapId('delivery_van'),
            1,
            [['days' => ['Sunday'], 'mode' => TimeRuleMode::OpenAllDay, 'timeSlots' => []]],
            new DateTimeImmutable('2026-12-08 09:00:00'),
        );

        $this->assertTrue($isApplied);
        $this->assertSame(['["Wednesday"]'], $this->getDatabaseConnection()->fetchFirstColumn('SELECT days FROM time_rule_definition WHERE map_definition_id = ?', [$bikeFleetMapId]));
        $this->assertSame(1, (int) $this->getDatabaseConnection()->fetchOne('SELECT time_rules_version FROM map_definition WHERE id = ?', [$bikeFleetMapId]));
    }

    public function testSaveReplacesTheRulesStoredInTheBaseEvenWhenTheLoadedRulesAreStale(): void
    {
        $mapId = $this->fetchMapId('delivery_van');
        $this->loadMapWithItsTimeRules($this->firstEntityManager, $mapId);
        $this->getDatabaseConnection()->executeStatement(
            "INSERT INTO time_rule_definition (map_definition_id, position, days, mode, time_slots) VALUES (?, 2, '[\"Wednesday\"]', 'open_all_day', '[]')",
            [$mapId],
        );

        $isApplied = $this->createReplacerOn($this->firstEntityManager)->replaceTimeRulesIfUnchanged(
            $mapId,
            1,
            [['days' => ['Sunday'], 'mode' => TimeRuleMode::OpenAllDay, 'timeSlots' => []]],
            new DateTimeImmutable('2026-12-08 09:00:00'),
        );

        $this->assertTrue($isApplied);
        $this->assertSame(['["Sunday"]'], $this->getDatabaseConnection()->fetchFirstColumn('SELECT days FROM time_rule_definition'));
        $this->assertSame([['Sunday']], $this->readTimeRuleDays($this->loadMapWithItsTimeRules($this->firstEntityManager, $mapId)));
    }

    public function testSaveKeepsTheLoadedMapManagedAndItReadsTheNewRules(): void
    {
        $mapId = $this->fetchMapId('delivery_van');
        $mapDefinition = $this->loadMapWithItsTimeRules($this->firstEntityManager, $mapId);

        $isApplied = $this->createReplacerOn($this->firstEntityManager)->replaceTimeRulesIfUnchanged(
            $mapId,
            1,
            [
                ['days' => ['Sunday'], 'mode' => TimeRuleMode::OpenAllDay, 'timeSlots' => []],
                ['days' => ['labor_day'], 'mode' => TimeRuleMode::ClosedAllDay, 'timeSlots' => []],
            ],
            new DateTimeImmutable('2026-12-08 09:00:00'),
        );

        $this->assertTrue($isApplied);
        $this->assertTrue($this->firstEntityManager->contains($mapDefinition));
        $this->assertSame([['Sunday'], ['labor_day']], $this->readTimeRuleDays($mapDefinition));
        $this->assertSame(2, $mapDefinition->getTimeRulesVersion());
        $this->assertSame('2026-12-08 09:00:00', $mapDefinition->getUpdatedAt()->format('Y-m-d H:i:s'));

        $mapDefinitionRepository = static::getContainer()->get(MapDefinitionRepository::class);
        $this->assertInstanceOf(MapDefinitionRepository::class, $mapDefinitionRepository);
        $this->assertSame([$mapDefinition], $mapDefinitionRepository->findAllWithTimeRules());
    }

    public function testUnknownMapIsRefused(): void
    {
        $isApplied = $this->createReplacerOn($this->firstEntityManager)->replaceTimeRulesIfUnchanged(
            9999,
            1,
            [['days' => ['Sunday'], 'mode' => TimeRuleMode::OpenAllDay, 'timeSlots' => []]],
            new DateTimeImmutable('2026-12-08 09:00:00'),
        );

        $this->assertFalse($isApplied);
        $this->assertSame(2, $this->countRows('time_rule_definition'));
    }

    private function createReplacerOn(EntityManagerInterface $entityManager): MapTimeRulesReplacer
    {
        $managerRegistry = $this->createStub(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($entityManager);

        return new MapTimeRulesReplacer($entityManager, new MapDefinitionRepository($managerRegistry));
    }

    /**
     * @return list<list<string>>
     */
    private function readTimeRuleDays(MapDefinition $mapDefinition): array
    {
        return array_map(static fn (TimeRuleDefinition $timeRule): array => $timeRule->getDays(), $mapDefinition->getTimeRules()->getValues());
    }

    private function loadMapWithItsTimeRules(EntityManagerInterface $entityManager, int $mapId): MapDefinition
    {
        $entityManager->clear();
        $mapDefinition = $entityManager->find(MapDefinition::class, $mapId);
        $this->assertInstanceOf(MapDefinition::class, $mapDefinition);
        $this->assertGreaterThan(0, $mapDefinition->getTimeRules()->count());

        return $mapDefinition;
    }
}
