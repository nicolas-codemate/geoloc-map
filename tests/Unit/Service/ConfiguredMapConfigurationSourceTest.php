<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ConfiguredMapConfigurationSource;
use App\Service\ConfiguredStorageMode;
use App\Service\DatabaseConfigurationStateResolver;
use App\Service\JsonMapConfigurationSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

class ConfiguredMapConfigurationSourceTest extends TestCase
{
    public function testHasMapNamedTellsWhetherTheSourceOfTheConfiguredStorageModeHasThatMap(): void
    {
        $source = new ConfiguredMapConfigurationSource(
            new ConfiguredStorageMode('json'),
            new ServiceLocator([
                JsonMapConfigurationSource::class => static fn (): JsonMapConfigurationSource => new JsonMapConfigurationSource([['mapName' => 'first_map']]),
            ]),
            static fn (): DatabaseConfigurationStateResolver => self::fail('json mode never looks for an encryption key.'),
        );

        $this->assertTrue($source->hasMapNamed('first_map'));
        $this->assertFalse($source->hasMapNamed('unknown_map'));
    }
}
