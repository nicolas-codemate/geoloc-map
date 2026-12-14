<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\ConfigurationStorageMode;
use App\Exception\InvalidConfigurationStorageModeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigurationStorageModeTest extends TestCase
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
    public function testAcceptedValueGivesItsStorageMode(string $environmentValue, ConfigurationStorageMode $expectedConfigurationStorageMode): void
    {
        $this->assertSame($expectedConfigurationStorageMode, ConfigurationStorageMode::fromEnvironmentValue($environmentValue));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidValueProvider(): iterable
    {
        yield 'upper case' => ['JSON'];
        yield 'empty' => [''];
        yield 'unknown storage mode' => ['sqlite'];
    }

    #[DataProvider('invalidValueProvider')]
    public function testInvalidValueIsRefusedWithTheAcceptedValues(string $environmentValue): void
    {
        $this->expectException(InvalidConfigurationStorageModeException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid value "%s" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.',
            $environmentValue,
        ));

        ConfigurationStorageMode::fromEnvironmentValue($environmentValue);
    }
}
