<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GeolocatedObjectDefinitionTest extends TestCase
{
    private const string SOURCE_REVISION_PATTERN = '/^[0-9a-f]{32}$/';

    public function testEachNewObjectGetsItsOwnSourceRevision(): void
    {
        $firstObject = $this->buildObject();
        $secondObject = $this->buildObject();

        $this->assertMatchesRegularExpression(self::SOURCE_REVISION_PATTERN, $firstObject->getSourceRevision());
        $this->assertMatchesRegularExpression(self::SOURCE_REVISION_PATTERN, $secondObject->getSourceRevision());
        $this->assertNotSame($firstObject->getSourceRevision(), $secondObject->getSourceRevision());
    }

    public function testRenamingAnObjectKeepsItsSourceRevision(): void
    {
        $object = $this->buildObject();
        $sourceRevisionBeforeRename = $object->getSourceRevision();

        $object->updateSource('Heavy truck', 'https://api.example.com/truck', ['apikey' => 'secret'], 'lat', 'lng', false);

        $this->assertSame('Heavy truck', $object->getName());
        $this->assertSame($sourceRevisionBeforeRename, $object->getSourceRevision());
    }

    public function testSavingAnObjectWithoutChangingItsSourceKeepsItsSourceRevision(): void
    {
        $object = $this->buildObject();
        $sourceRevisionBeforeSave = $object->getSourceRevision();

        $object->updateSource('Truck', 'https://api.example.com/truck', ['apikey' => 'secret'], 'lat', 'lng', false);

        $this->assertSame($sourceRevisionBeforeSave, $object->getSourceRevision());
    }

    /**
     * @return iterable<string, array{string, array<mixed>|null, string, string, bool}>
     */
    public static function changedSourceProvider(): iterable
    {
        yield 'url' => ['https://api.example.com/other-truck', ['apikey' => 'secret'], 'lat', 'lng', false];
        yield 'query parameters' => ['https://api.example.com/truck', ['apikey' => 'other-secret'], 'lat', 'lng', false];
        yield 'latitude path' => ['https://api.example.com/truck', ['apikey' => 'secret'], 'data.lat', 'lng', false];
        yield 'longitude path' => ['https://api.example.com/truck', ['apikey' => 'secret'], 'lat', 'data.lng', false];
        yield 'source type' => ['https://api.example.com/truck', ['apikey' => 'secret'], 'lat', 'lng', true];
    }

    /**
     * @param array<mixed>|null $queryParameters
     */
    #[DataProvider('changedSourceProvider')]
    public function testChangingTheSourceOfAnObjectRenewsItsSourceRevision(string $url, ?array $queryParameters, string $latitudeJsonPath, string $longitudeJsonPath, bool $sandboxEnabled): void
    {
        $object = $this->buildObject();
        $sourceRevisionBeforeChange = $object->getSourceRevision();

        $object->updateSource('Truck', $url, $queryParameters, $latitudeJsonPath, $longitudeJsonPath, $sandboxEnabled);

        $this->assertMatchesRegularExpression(self::SOURCE_REVISION_PATTERN, $object->getSourceRevision());
        $this->assertNotSame($sourceRevisionBeforeChange, $object->getSourceRevision());
    }

    private function buildObject(): GeolocatedObjectDefinition
    {
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, 5000, 600, null, new DateTimeImmutable('2026-12-14 10:00:00'));

        return new GeolocatedObjectDefinition($mapDefinition, 0, 'Truck', 'https://api.example.com/truck', ['apikey' => 'secret'], 'lat', 'lng', false);
    }
}
