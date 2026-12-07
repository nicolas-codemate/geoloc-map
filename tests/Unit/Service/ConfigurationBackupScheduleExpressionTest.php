<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\InvalidBackupScheduleException;
use App\Service\ConfigurationBackupScheduleExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigurationBackupScheduleExpressionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedScheduleExpressionProvider(): iterable
    {
        yield 'default' => ['0 3 * * *', '0 3 * * *'];
        yield 'surrounded by spaces' => [' */5 * * * * ', '*/5 * * * *'];
        yield 'alias' => ['@daily', '@daily'];
    }

    #[DataProvider('acceptedScheduleExpressionProvider')]
    public function testCronExpressionIsAccepted(string $configuredScheduleExpression, string $expectedScheduleExpression): void
    {
        $scheduleExpression = new ConfigurationBackupScheduleExpression($configuredScheduleExpression);

        $this->assertSame($expectedScheduleExpression, $scheduleExpression->resolve());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedScheduleExpressionProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'minute out of range' => ['61 * * * *'];
        yield 'plain words' => ['every day'];
        yield 'four fields' => ['0 3 * *'];
    }

    #[DataProvider('refusedScheduleExpressionProvider')]
    public function testAnythingElseIsRefusedWithTheConfiguredValue(string $configuredScheduleExpression): void
    {
        $scheduleExpression = new ConfigurationBackupScheduleExpression($configuredScheduleExpression);

        $this->expectException(InvalidBackupScheduleException::class);
        $this->expectExceptionMessage(sprintf('GEOLOC_BACKUP_SCHEDULE is "%s": a cron expression is expected, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server). It sets when the scheduler service writes a configuration backup.', $configuredScheduleExpression));

        $scheduleExpression->resolve();
    }
}
