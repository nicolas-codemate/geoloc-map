<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\ConfigurationSource;
use App\Exception\InvalidConfigurationSourceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigurationSourceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ConfigurationSource}>
     */
    public static function acceptedValueProvider(): iterable
    {
        yield 'json' => ['json', ConfigurationSource::Json];
        yield 'database' => ['database', ConfigurationSource::Database];
    }

    #[DataProvider('acceptedValueProvider')]
    public function testAcceptedValueGivesItsSource(string $environmentValue, ConfigurationSource $expectedConfigurationSource): void
    {
        $this->assertSame($expectedConfigurationSource, ConfigurationSource::fromEnvironmentValue($environmentValue));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidValueProvider(): iterable
    {
        yield 'upper case' => ['JSON'];
        yield 'empty' => [''];
        yield 'unknown source' => ['sqlite'];
    }

    #[DataProvider('invalidValueProvider')]
    public function testInvalidValueIsRefusedWithTheAcceptedValues(string $environmentValue): void
    {
        $this->expectException(InvalidConfigurationSourceException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid value "%s" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.',
            $environmentValue,
        ));

        ConfigurationSource::fromEnvironmentValue($environmentValue);
    }
}
