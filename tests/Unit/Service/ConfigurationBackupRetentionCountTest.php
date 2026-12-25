<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\InvalidBackupRetentionCountException;
use App\Service\ConfigurationBackupRetentionCount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigurationBackupRetentionCountTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function acceptedRetentionCountProvider(): iterable
    {
        yield 'default' => ['30', 30];
        yield 'surrounded by spaces' => [' 3 ', 3];
        yield 'smallest accepted' => ['2', 2];
        yield 'two digits' => ['10', 10];
    }

    #[DataProvider('acceptedRetentionCountProvider')]
    public function testWholeNumberOfAtLeastTwoIsAccepted(string $configuredRetentionCount, int $expectedRetentionCount): void
    {
        $retentionCount = new ConfigurationBackupRetentionCount($configuredRetentionCount);

        $this->assertSame($expectedRetentionCount, $retentionCount->resolve());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedRetentionCountProvider(): iterable
    {
        yield 'one' => ['1'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'not a number' => ['abc'];
        yield 'empty' => [''];
        yield 'decimal' => ['3.5'];
        yield 'exponent' => ['1e3'];
    }

    #[DataProvider('refusedRetentionCountProvider')]
    public function testAnythingElseIsRefusedWithTheConfiguredValue(string $configuredRetentionCount): void
    {
        $retentionCount = new ConfigurationBackupRetentionCount($configuredRetentionCount);

        $this->expectException(InvalidBackupRetentionCountException::class);
        $this->expectExceptionMessage(sprintf('GEOLOC_BACKUP_RETENTION_COUNT is "%s": a whole number of 2 or more is expected (default 30).', $configuredRetentionCount));

        $retentionCount->resolve();
    }
}
