<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\JsonMapConfigurationSource;
use PHPUnit\Framework\TestCase;

class JsonMapConfigurationSourceTest extends TestCase
{
    public function testFindByMapNameReturnsTheMatchingMapConfiguration(): void
    {
        $source = new JsonMapConfigurationSource([
            ['mapName' => 'first_map', 'default_zoom_level' => 10],
            ['mapName' => 'second_map', 'default_zoom_level' => 14],
        ]);

        $mapConfiguration = $source->findByMapName('second_map');

        $this->assertSame(['mapName' => 'second_map', 'default_zoom_level' => 14], $mapConfiguration);
    }

    public function testFindByMapNameReturnsNullForAnUnknownMapName(): void
    {
        $source = new JsonMapConfigurationSource([
            ['mapName' => 'first_map'],
        ]);

        $this->assertNull($source->findByMapName('unknown_map'));
    }

    public function testFindByMapNameIgnoresEntriesWithoutMapName(): void
    {
        $source = new JsonMapConfigurationSource([
            ['default_zoom_level' => 10],
            'not an array',
            ['mapName' => 'first_map'],
        ]);

        $this->assertSame(['mapName' => 'first_map'], $source->findByMapName('first_map'));
        $this->assertNull($source->findByMapName(''));
    }

    public function testHasMapNamedTellsWhetherAMapOfThatNameExists(): void
    {
        $source = new JsonMapConfigurationSource([
            ['default_zoom_level' => 10],
            ['mapName' => 'first_map'],
        ]);

        $this->assertTrue($source->hasMapNamed('first_map'));
        $this->assertFalse($source->hasMapNamed('unknown_map'));
        $this->assertFalse($source->hasMapNamed(''));
    }

    public function testFindAllReturnsEveryMapConfigurationInOrder(): void
    {
        $source = new JsonMapConfigurationSource([
            ['mapName' => 'first_map'],
            'not an array',
            ['mapName' => 'second_map'],
        ]);

        $this->assertSame(
            [['mapName' => 'first_map'], ['mapName' => 'second_map']],
            $source->findAll(),
        );
    }

    public function testJsonModeHasNoManualClosure(): void
    {
        $source = new JsonMapConfigurationSource([['mapName' => 'first_map']]);

        $this->assertNull($source->findManualClosureByMapName('first_map'));
    }
}
