<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\ConfigurationStorageMode;
use App\Exception\InvalidConfigurationStorageModeException;
use App\Service\ConfiguredStorageMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfiguredStorageModeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ConfigurationStorageMode}>
     */
    public static function acceptedValueProvider(): iterable
    {
        yield 'json' => ['json', ConfigurationStorageMode::Json];
        yield 'database' => ['database', ConfigurationStorageMode::Database];
    }

    #[DataProvider('acceptedValueProvider')]
    public function testAcceptedValueResolvesToItsStorageMode(string $configuredValue, ConfigurationStorageMode $expectedConfigurationStorageMode): void
    {
        $configuredStorageMode = new ConfiguredStorageMode($configuredValue);

        $this->assertSame($expectedConfigurationStorageMode, $configuredStorageMode->resolve());
    }

    public function testInvalidValueIsRefusedWithTheAcceptedValuesWhenResolved(): void
    {
        $configuredStorageMode = new ConfiguredStorageMode('sqlite');

        $this->expectException(InvalidConfigurationStorageModeException::class);
        $this->expectExceptionMessage('Invalid value "sqlite" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.');

        $configuredStorageMode->resolve();
    }

    public function testInvalidValueIsNotRefusedBeforeItIsResolved(): void
    {
        $configuredStorageMode = new ConfiguredStorageMode('sqlite');

        $this->assertInstanceOf(ConfiguredStorageMode::class, $configuredStorageMode);
    }
}
