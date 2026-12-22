<?php

declare(strict_types=1);

namespace App\Tests\Unit\Form\Model;

use App\Entity\MapDefinition;
use App\Form\Model\MapSettings;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class MapSettingsTest extends TestCase
{
    public function testSettingsOfANewMapHoldTheDefaultValuesAndNoName(): void
    {
        $mapSettings = MapSettings::forNewMap();

        $this->assertNull($mapSettings->mapDefinitionId);
        $this->assertNull($mapSettings->originalName);
        $this->assertNull($mapSettings->name);
        $this->assertSame(46.6, $mapSettings->defaultLatitude);
        $this->assertSame(2.4, $mapSettings->defaultLongitude);
        $this->assertSame(12, $mapSettings->defaultZoomLevel);
        $this->assertSame(5, $mapSettings->refreshIntervalInSeconds);
        $this->assertSame(10, $mapSettings->lastKnownPositionMaxAgeInMinutes);
        $this->assertNull($mapSettings->customMessage);
    }

    public function testCreatedMapHoldsEverySettingInTheStoredUnits(): void
    {
        $createdAt = new DateTimeImmutable('2026-12-06 10:00:00');

        $mapDefinition = $this->createFilledSettings()->createMapDefinition($createdAt);

        $this->assertSame(['trucks', 43.6, 1.44, 7, 30000, 1200, 'Hors service'], $this->readSettings($mapDefinition));
        $this->assertSame($createdAt, $mapDefinition->getCreatedAt());
        $this->assertSame($createdAt, $mapDefinition->getUpdatedAt());
    }

    public function testAppliedSettingsReplaceEveryValueAndKeepTheCreationDate(): void
    {
        $createdAt = new DateTimeImmutable('2026-12-06 10:00:00');
        $updatedAt = new DateTimeImmutable('2026-12-07 11:00:00');
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, 5000, 600, null, $createdAt);

        $this->createFilledSettings()->applyTo($mapDefinition, $updatedAt);

        $this->assertSame(['trucks', 43.6, 1.44, 7, 30000, 1200, 'Hors service'], $this->readSettings($mapDefinition));
        $this->assertSame($createdAt, $mapDefinition->getCreatedAt());
        $this->assertSame($updatedAt, $mapDefinition->getUpdatedAt());
    }

    public function testBlankCustomMessageIsStoredAsNoMessage(): void
    {
        $mapSettings = $this->createFilledSettings();
        $mapSettings->customMessage = '   ';
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, 5000, 600, 'Hors service', new DateTimeImmutable('2026-12-06 10:00:00'));

        $mapSettings->applyTo($mapDefinition, new DateTimeImmutable('2026-12-07 11:00:00'));

        $this->assertNull($mapDefinition->getCustomMessage());
        $this->assertNull($mapSettings->createMapDefinition(new DateTimeImmutable('2026-12-06 10:00:00'))->getCustomMessage());
    }

    private function createFilledSettings(): MapSettings
    {
        $mapSettings = new MapSettings();
        $mapSettings->name = 'trucks';
        $mapSettings->defaultLatitude = 43.6;
        $mapSettings->defaultLongitude = 1.44;
        $mapSettings->defaultZoomLevel = 7;
        $mapSettings->refreshIntervalInSeconds = 30;
        $mapSettings->lastKnownPositionMaxAgeInMinutes = 20;
        $mapSettings->customMessage = 'Hors service';

        return $mapSettings;
    }

    /**
     * @return list<string|float|int|null>
     */
    private function readSettings(MapDefinition $mapDefinition): array
    {
        return [
            $mapDefinition->getName(),
            $mapDefinition->getDefaultLatitude(),
            $mapDefinition->getDefaultLongitude(),
            $mapDefinition->getDefaultZoomLevel(),
            $mapDefinition->getRefreshInterval(),
            $mapDefinition->getLastKnownPositionMaxAge(),
            $mapDefinition->getCustomMessage(),
        ];
    }
}
