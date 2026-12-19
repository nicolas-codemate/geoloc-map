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

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedValueProvider(): iterable
    {
        yield 'unknown mode' => ['sqlite'];
        yield 'accepted mode in upper case' => ['JSON'];
        yield 'accepted mode with a capital letter' => ['Database'];
    }

    #[DataProvider('refusedValueProvider')]
    public function testInvalidValueIsRefusedWithTheAcceptedValuesWhenResolved(string $refusedValue): void
    {
        $configuredStorageMode = new ConfiguredStorageMode($refusedValue);

        $this->expectException(InvalidConfigurationStorageModeException::class);
        $this->expectExceptionMessage(sprintf('Invalid value "%s" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.', $refusedValue));

        $configuredStorageMode->resolve();
    }

    public function testInvalidValueIsNotRefusedBeforeItIsResolved(): void
    {
        $configuredStorageMode = new ConfiguredStorageMode('sqlite');

        $this->assertInstanceOf(ConfiguredStorageMode::class, $configuredStorageMode);
    }
}
