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
        yield 'leap day' => ['0 0 29 2 *', '0 0 29 2 *'];
        yield 'day of month or day of week' => ['0 0 31 2 1', '0 0 31 2 1'];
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function neverFiringScheduleExpressionProvider(): iterable
    {
        yield '31 February' => ['0 0 31 2 *'];
        yield '30 February' => ['0 0 30 2 *'];
        yield '31 April' => ['0 0 31 4 *'];
    }

    #[DataProvider('neverFiringScheduleExpressionProvider')]
    public function testCronExpressionThatMatchesNoDateIsRefusedWithTheConfiguredValue(string $configuredScheduleExpression): void
    {
        $scheduleExpression = new ConfigurationBackupScheduleExpression($configuredScheduleExpression);

        $this->expectException(InvalidBackupScheduleException::class);
        $this->expectExceptionMessage(sprintf('GEOLOC_BACKUP_SCHEDULE is "%s": this cron expression matches no date, such as 31 February, so the scheduler service would never write a configuration backup. Give a date that exists, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server).', $configuredScheduleExpression));

        $scheduleExpression->resolve();
    }
}
