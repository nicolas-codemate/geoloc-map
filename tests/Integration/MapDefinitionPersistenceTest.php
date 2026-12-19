<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Entity\MapManualClosure;
use App\Entity\TimeRuleDefinition;
use App\Enum\TimeRuleMode;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\MapTimeRulesReplacer;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class MapDefinitionPersistenceTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private EntityManagerInterface $entityManager;

    private MapDefinitionRepository $mapDefinitionRepository;

    private MapManualClosureRepository $mapManualClosureRepository;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
        $this->createDatabaseSchema(self::bootKernel());

        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->mapDefinitionRepository = $container->get(MapDefinitionRepository::class);
        $this->mapManualClosureRepository = $container->get(MapManualClosureRepository::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testManualClosureRoundTripKeepsTheSameInstantsWhateverTheirZone(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $closedAt = new DateTimeImmutable('2026-12-12 09:00:00', new DateTimeZone('UTC'));
        $reopensAt = new DateTimeImmutable('2026-12-15 07:00:00', new DateTimeZone('UTC'));
        $this->closeStoredMapManually('delivery_van', $closedAt, $reopensAt);

        $manualClosure = $this->mapManualClosureRepository->findManualClosureByMapName('delivery_van');

        $this->assertNotNull($manualClosure);
        $this->assertSame($closedAt->getTimestamp(), $manualClosure->startedAt->getTimestamp());
        $this->assertSame($reopensAt->getTimestamp(), $manualClosure->reopensAt?->getTimestamp());
    }

    public function testManualClosureIsStoredInUtcAndReadBackInTheDefaultZone(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $parisZone = new DateTimeZone('Europe/Paris');
        $this->closeStoredMapManually('delivery_van', new DateTimeImmutable('2026-12-12 10:00:00', $parisZone), null);

        $storedStartedAt = $this->getDatabaseConnection()->fetchOne('SELECT started_at FROM map_manual_closure WHERE map_name = ?', ['delivery_van']);

        $this->assertSame('2026-12-12 09:00:00', $storedStartedAt);
        $manualClosure = $this->mapManualClosureRepository->findManualClosureByMapName('delivery_van');
        $this->assertSame('Europe/Paris', $manualClosure?->startedAt->getTimezone()->getName());
        $this->assertSame('2026-12-12T10:00:00+01:00', $manualClosure->startedAt->format('c'));
    }

    public function testManualClosureIsReadInTheDefaultZoneRightAfterItIsSavedWithoutReloading(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->entityManager->persist(new MapManualClosure('delivery_van', new DateTimeImmutable('2026-12-12 09:00:00', new DateTimeZone('UTC')), null));
        $this->entityManager->flush();

        $manualClosure = $this->mapManualClosureRepository->findManualClosureByMapName('delivery_van');

        $this->assertSame('Europe/Paris', $manualClosure?->startedAt->getTimezone()->getName());
        $this->assertSame('2026-12-12T10:00:00+01:00', $manualClosure->startedAt->format('c'));
    }

    public function testReopeningClearsTheManualClosure(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->closeStoredMapManually('delivery_van', new DateTimeImmutable('2026-12-12 10:00:00'), null);
        $this->assertNotNull($this->mapManualClosureRepository->findManualClosureByMapName('delivery_van'));

        $this->mapManualClosureRepository->deleteManualClosureOfMap('delivery_van');

        $this->assertNull($this->mapManualClosureRepository->findManualClosureByMapName('delivery_van'));
        $this->assertSame(0, $this->countRows('map_manual_closure'));
    }

    public function testClosureOfAMapDeletedBeforeItIsStoredIsNotStored(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->getDatabaseConnection()->executeStatement("DELETE FROM map_definition WHERE name = 'delivery_van'");

        $this->mapManualClosureRepository->storeManualClosureOfExistingMap('delivery_van', new DateTimeImmutable('2026-12-12 10:00:00'), null);

        $this->assertSame(0, $this->countRows('map_manual_closure'));
    }

    public function testClosureStoredOverAClosureStoredMeanwhileReplacesIt(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->storeLeftoverManualClosure('delivery_van', '2026-12-12 08:59:59');

        $this->mapManualClosureRepository->storeManualClosureOfExistingMap(
            'delivery_van',
            new DateTimeImmutable('2026-12-12 09:00:00', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-15 07:00:00', new DateTimeZone('UTC')),
        );

        $this->assertSame(
            [['started_at' => '2026-12-12 09:00:00', 'reopens_at' => '2026-12-15 07:00:00']],
            $this->getDatabaseConnection()->fetchAllAssociative('SELECT started_at, reopens_at FROM map_manual_closure'),
        );
    }

    public function testManualClosureIsFoundByTheExactNameOnly(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->closeStoredMapManually('delivery_van', new DateTimeImmutable('2026-12-12 10:00:00'), null);

        $this->assertNotNull($this->mapManualClosureRepository->findManualClosureByMapName('delivery_van'));
        $this->assertNull($this->mapManualClosureRepository->findManualClosureByMapName('Delivery_Van'));
        $this->assertNull($this->mapManualClosureRepository->findManualClosureByMapName('unknown_map'));
        $this->assertSame(['delivery_van'], array_keys($this->mapManualClosureRepository->findManualClosuresKeyedByMapName()));
    }

    public function testManualClosureMovesToTheNewNameOfARenamedMapAndLeavesTheOtherClosuresAlone(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_truck');
        $this->closeStoredMapManually('delivery_van', new DateTimeImmutable('2026-12-12 10:00:00'), null);
        $this->closeStoredMapManually('delivery_truck', new DateTimeImmutable('2026-12-12 11:00:00'), null);

        $this->mapManualClosureRepository->moveManualClosureToMapName('delivery_van', 'delivery_bike');

        $closedMapNames = array_keys($this->mapManualClosureRepository->findManualClosuresKeyedByMapName());
        sort($closedMapNames);
        $this->assertSame(['delivery_bike', 'delivery_truck'], $closedMapNames);
    }

    public function testClosuresOfMissingMapsAreDeletedAndTheOthersKept(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->closeStoredMapManually('delivery_van', new DateTimeImmutable('2026-12-12 10:00:00'), null);
        $this->storeLeftoverManualClosure('deleted_map', '2026-12-12 10:00:00');

        $this->mapManualClosureRepository->deleteManualClosuresOfMissingMaps();

        $this->assertSame(['delivery_van'], array_keys($this->mapManualClosureRepository->findManualClosuresKeyedByMapName()));
    }

    public function testMapIsReloadedWithItsTimeRulesAndGeolocatedObjectsInInsertionOrder(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->entityManager->clear();

        $reloadedMapDefinition = $this->mapDefinitionRepository->findOneWithTimeRulesAndGeolocatedObjectsByName('delivery_van');

        $this->assertInstanceOf(MapDefinition::class, $reloadedMapDefinition);
        $this->assertSame('delivery_van', $reloadedMapDefinition->getName());
        $this->assertSame(48.8575, $reloadedMapDefinition->getDefaultLatitude());
        $this->assertSame(2.3514, $reloadedMapDefinition->getDefaultLongitude());
        $this->assertSame(12, $reloadedMapDefinition->getDefaultZoomLevel());
        $this->assertSame(5000, $reloadedMapDefinition->getRefreshInterval());
        $this->assertSame('Véhicule non disponible', $reloadedMapDefinition->getCustomMessage());
        $this->assertSame('2026-12-06 10:30:00', $reloadedMapDefinition->getCreatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 10:30:00', $reloadedMapDefinition->getUpdatedAt()->format('Y-m-d H:i:s'));

        $timeRules = $reloadedMapDefinition->getTimeRules()->getValues();
        $this->assertCount(2, $timeRules);
        $this->assertSame(0, $timeRules[0]->getPosition());
        $this->assertSame(['Monday', 'Tuesday'], $timeRules[0]->getDays());
        $this->assertSame(TimeRuleMode::TimeSlots, $timeRules[0]->getMode());
        $this->assertSame(
            [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
            $timeRules[0]->getTimeSlots(),
        );
        $this->assertSame(1, $timeRules[1]->getPosition());
        $this->assertSame(['christmas'], $timeRules[1]->getDays());
        $this->assertSame(TimeRuleMode::ClosedAllDay, $timeRules[1]->getMode());
        $this->assertSame([], $timeRules[1]->getTimeSlots());

        $geolocatedObjects = $reloadedMapDefinition->getGeolocatedObjects()->getValues();
        $this->assertCount(2, $geolocatedObjects);
        $this->assertSame(0, $geolocatedObjects[0]->getPosition());
        $this->assertSame('Van', $geolocatedObjects[0]->getName());
        $this->assertSame('https://api.example.com/van', $geolocatedObjects[0]->getUrl());
        $this->assertSame(['token' => 'abc', 'units' => ['metric']], $geolocatedObjects[0]->getQueryParameters());
        $this->assertSame('data.position.lat', $geolocatedObjects[0]->getLatitudeJsonPath());
        $this->assertSame('data.position.lng', $geolocatedObjects[0]->getLongitudeJsonPath());
        $this->assertFalse($geolocatedObjects[0]->isSandboxEnabled());
        $this->assertSame(1, $geolocatedObjects[1]->getPosition());
        $this->assertSame('Sandbox truck', $geolocatedObjects[1]->getName());
        $this->assertNull($geolocatedObjects[1]->getUrl());
        $this->assertNull($geolocatedObjects[1]->getQueryParameters());
        $this->assertNull($geolocatedObjects[1]->getLatitudeJsonPath());
        $this->assertNull($geolocatedObjects[1]->getLongitudeJsonPath());
        $this->assertTrue($geolocatedObjects[1]->isSandboxEnabled());
    }

    public function testTimeRulesAndGeolocatedObjectsAreReloadedInPositionOrder(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->entityManager->clear();
        $this->getDatabaseConnection()->executeStatement('UPDATE time_rule_definition SET position = position + 10');
        $this->getDatabaseConnection()->executeStatement('UPDATE time_rule_definition SET position = 11 - position');
        $this->getDatabaseConnection()->executeStatement('UPDATE geolocated_object_definition SET position = position + 10');
        $this->getDatabaseConnection()->executeStatement('UPDATE geolocated_object_definition SET position = 11 - position');

        $reloadedMapDefinition = $this->mapDefinitionRepository->findOneWithTimeRulesAndGeolocatedObjectsByName('delivery_van');

        $this->assertInstanceOf(MapDefinition::class, $reloadedMapDefinition);
        $reloadedTimeRuleDays = array_map(
            static fn (TimeRuleDefinition $timeRule): array => $timeRule->getDays(),
            $reloadedMapDefinition->getTimeRules()->getValues(),
        );
        $this->assertSame([['christmas'], ['Monday', 'Tuesday']], $reloadedTimeRuleDays);
        $reloadedGeolocatedObjectNames = array_map(
            static fn (GeolocatedObjectDefinition $geolocatedObject): string => $geolocatedObject->getName(),
            $reloadedMapDefinition->getGeolocatedObjects()->getValues(),
        );
        $this->assertSame(['Sandbox truck', 'Van'], $reloadedGeolocatedObjectNames);
    }

    public function testUnknownMapNameFindsNothing(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');

        $this->assertNull($this->mapDefinitionRepository->findOneWithTimeRulesAndGeolocatedObjectsByName('unknown_map'));
    }

    public function testAllMapsAreReloadedOnceEachInInsertionOrder(): void
    {
        $this->assertFalse($this->mapDefinitionRepository->hasAnyMapDefinition());
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('zeta_map');
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('alpha_map');
        $this->entityManager->clear();

        $reloadedMapDefinitions = $this->mapDefinitionRepository->findAllWithTimeRulesAndGeolocatedObjects();

        $this->assertTrue($this->mapDefinitionRepository->hasAnyMapDefinition());
        $reloadedMapNames = array_map(
            static fn (MapDefinition $mapDefinition): string => $mapDefinition->getName(),
            $reloadedMapDefinitions,
        );
        $this->assertSame(['zeta_map', 'alpha_map'], $reloadedMapNames);
        foreach ($reloadedMapDefinitions as $reloadedMapDefinition) {
            $this->assertCount(2, $reloadedMapDefinition->getTimeRules());
            $this->assertCount(2, $reloadedMapDefinition->getGeolocatedObjects());
        }
    }

    public function testReplacingTimeRulesDeletesTheOldRowsAndKeepsTheGeolocatedObjects(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->entityManager->clear();
        $mapTimeRulesReplacer = static::getContainer()->get(MapTimeRulesReplacer::class);

        $isReplaced = $mapTimeRulesReplacer->replaceTimeRulesIfUnchanged(
            $this->fetchMapId('delivery_van'),
            1,
            [
                ['days' => ['Sunday'], 'mode' => TimeRuleMode::OpenAllDay, 'timeSlots' => []],
                ['days' => ['labor_day'], 'mode' => TimeRuleMode::ClosedAllDay, 'timeSlots' => []],
                ['days' => ['Monday'], 'mode' => TimeRuleMode::TimeSlots, 'timeSlots' => [['startTime' => '09:00', 'endTime' => '10:00']]],
            ],
            new DateTimeImmutable('2026-12-07 08:00:00'),
        );
        $this->entityManager->clear();

        $this->assertTrue($isReplaced);
        $reloadedMapDefinition = $this->mapDefinitionRepository->findOneWithTimeRulesAndGeolocatedObjectsByName('delivery_van');
        $this->assertInstanceOf(MapDefinition::class, $reloadedMapDefinition);
        $timeRules = $reloadedMapDefinition->getTimeRules()->getValues();
        $this->assertSame([['Sunday'], ['labor_day'], ['Monday']], array_map(static fn (TimeRuleDefinition $timeRule): array => $timeRule->getDays(), $timeRules));
        $this->assertSame([0, 1, 2], array_map(static fn (TimeRuleDefinition $timeRule): int => $timeRule->getPosition(), $timeRules));
        $this->assertSame(3, $this->countRows('time_rule_definition'));
        $this->assertSame(2, $this->countRows('geolocated_object_definition'));
        $this->assertSame('2026-12-07 08:00:00', $reloadedMapDefinition->getUpdatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 10:30:00', $reloadedMapDefinition->getCreatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame(2, $reloadedMapDefinition->getTimeRulesVersion());
    }

    public function testTwoTimeRulesOfOneMapCannotShareTheSamePosition(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $mapId = $this->fetchMapId('delivery_van');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->getDatabaseConnection()->executeStatement(
            "INSERT INTO time_rule_definition (map_definition_id, position, days, mode, time_slots) VALUES (?, 0, '[]', 'open_all_day', '[]')",
            [$mapId],
        );
    }

    public function testTwoGeolocatedObjectsOfOneMapCannotShareTheSamePosition(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $mapId = $this->fetchMapId('delivery_van');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->getDatabaseConnection()->executeStatement(
            "INSERT INTO geolocated_object_definition (map_definition_id, position, name, sandbox_enabled, source_revision) VALUES (?, 0, 'Duplicate', 0, 'revision')",
            [$mapId],
        );
    }

    public function testDeletingAMapRowDeletesItsTimeRulesAndGeolocatedObjects(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');

        $this->getDatabaseConnection()->executeStatement('DELETE FROM map_definition');

        $this->assertSame(0, $this->countRows('time_rule_definition'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    public function testTwoMapsCannotShareTheSameName(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
    }

    public function testNextGeolocatedObjectPositionFollowsTheHighestPositionOfTheMap(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('spare_map');
        $this->entityManager->clear();
        $mapDefinition = $this->mapDefinitionRepository->find($this->fetchMapId('delivery_van'));
        $this->assertInstanceOf(MapDefinition::class, $mapDefinition);

        $this->assertSame(2, $this->mapDefinitionRepository->findNextGeolocatedObjectPosition($mapDefinition));

        $this->getDatabaseConnection()->executeStatement("DELETE FROM geolocated_object_definition WHERE name = 'Van' AND map_definition_id = ?", [$mapDefinition->getId()]);
        $this->assertSame(2, $this->mapDefinitionRepository->findNextGeolocatedObjectPosition($mapDefinition));

        $this->getDatabaseConnection()->executeStatement('DELETE FROM geolocated_object_definition WHERE map_definition_id = ?', [$mapDefinition->getId()]);
        $this->assertSame(0, $this->mapDefinitionRepository->findNextGeolocatedObjectPosition($mapDefinition));
    }

    public function testAGeolocatedObjectCannotBeAppendedToAStoredMap(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->entityManager->clear();
        $storedMapDefinition = $this->mapDefinitionRepository->find($this->fetchMapId('delivery_van'));
        $this->assertInstanceOf(MapDefinition::class, $storedMapDefinition);

        $this->expectException(LogicException::class);

        $storedMapDefinition->appendGeolocatedObject('Scooter', null, null, null, null, false);
    }

    public function testAnObjectAppendedToAnUnsavedMapTakesTheHighestPositionPlusOne(): void
    {
        $unsavedMapDefinition = new MapDefinition('unsaved_map', 48.8575, 2.3514, 12, 5000, 600, null, new DateTimeImmutable('2026-12-06 10:30:00'));
        $unsavedMapDefinition->appendGeolocatedObject('First', null, null, null, null, false);
        $middleObject = $unsavedMapDefinition->appendGeolocatedObject('Second', null, null, null, null, false);
        $unsavedMapDefinition->appendGeolocatedObject('Third', null, null, null, null, false);
        $unsavedMapDefinition->getGeolocatedObjects()->removeElement($middleObject);

        $appendedObject = $unsavedMapDefinition->appendGeolocatedObject('Fourth', null, null, null, null, false);

        $this->assertSame(3, $appendedObject->getPosition());
    }

    public function testAGeolocatedObjectIsFoundOnlyThroughItsOwnMap(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('spare_map');
        $this->entityManager->clear();
        $deliveryVanMapId = $this->fetchMapId('delivery_van');
        $spareMapId = $this->fetchMapId('spare_map');
        $vanId = (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ? AND map_definition_id = ?', ['Van', $deliveryVanMapId]);

        $van = $this->mapDefinitionRepository->findGeolocatedObjectOfMap($deliveryVanMapId, $vanId);
        $this->assertInstanceOf(GeolocatedObjectDefinition::class, $van);
        $this->assertSame($vanId, $van->getId());
        $this->assertSame(['token' => 'abc', 'units' => ['metric']], $van->getQueryParameters());
        $this->assertNull($this->mapDefinitionRepository->findGeolocatedObjectOfMap($spareMapId, $vanId));

        $this->assertSame(['id' => $vanId, 'name' => 'Van'], $this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($deliveryVanMapId, $vanId));
        $this->assertNull($this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($spareMapId, $vanId));
    }

    public function testDeletingAGeolocatedObjectLeavesTheOthersAndTheOtherMaps(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('spare_map');
        $this->entityManager->clear();
        $deliveryVanMapId = $this->fetchMapId('delivery_van');
        $spareMapId = $this->fetchMapId('spare_map');
        $vanId = (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ? AND map_definition_id = ?', ['Van', $deliveryVanMapId]);

        $this->mapDefinitionRepository->deleteGeolocatedObjectOfMap($spareMapId, $vanId);
        $this->assertSame(4, $this->countRows('geolocated_object_definition'));

        $this->mapDefinitionRepository->deleteGeolocatedObjectOfMap($deliveryVanMapId, $vanId);
        $this->assertSame(3, $this->countRows('geolocated_object_definition'));
        $this->assertNull($this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($deliveryVanMapId, $vanId));
    }

    public function testNameLookupIsCaseInsensitiveAndLimitedToTheMap(): void
    {
        $this->persistMapWithTwoTimeRulesAndTwoGeolocatedObjects('delivery_van');
        $this->entityManager->clear();
        $deliveryVanMapId = $this->fetchMapId('delivery_van');
        $vanId = (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', ['Van']);

        $this->assertTrue($this->mapDefinitionRepository->existsGeolocatedObjectNamedInMapIgnoringCase($deliveryVanMapId, 'VAN', null));
        $this->assertFalse($this->mapDefinitionRepository->existsGeolocatedObjectNamedInMapIgnoringCase($deliveryVanMapId, 'VAN', $vanId));
        $this->assertFalse($this->mapDefinitionRepository->existsGeolocatedObjectNamedInMapIgnoringCase($deliveryVanMapId + 1, 'Van', null));
    }

    private function persistMapWithTwoTimeRulesAndTwoGeolocatedObjects(string $mapName): void
    {
        $mapDefinition = new MapDefinition(
            $mapName,
            48.8575,
            2.3514,
            12,
            5000,
            600,
            'Véhicule non disponible',
            new DateTimeImmutable('2026-12-06 10:30:00'),
        );
        $mapDefinition->appendTimeRule(
            ['Monday', 'Tuesday'],
            TimeRuleMode::TimeSlots,
            [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
        );
        $mapDefinition->appendTimeRule(['christmas'], TimeRuleMode::ClosedAllDay, []);
        $mapDefinition->appendGeolocatedObject(
            'Van',
            'https://api.example.com/van',
            ['token' => 'abc', 'units' => ['metric']],
            'data.position.lat',
            'data.position.lng',
            false,
        );
        $mapDefinition->appendGeolocatedObject('Sandbox truck', null, null, null, null, true);

        $this->entityManager->persist($mapDefinition);
        $this->entityManager->flush();
    }
}
