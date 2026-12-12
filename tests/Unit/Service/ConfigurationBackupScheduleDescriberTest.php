<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ConfigurationBackupScheduleDescriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigurationBackupScheduleDescriberTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function cronExpressionProvider(): iterable
    {
        yield 'every day at 3 o\'clock' => ['0 3 * * *', 'chaque jour à 3h'];
        yield 'every day at half past 3' => ['30 3 * * *', 'chaque jour à 3h30'];
        yield 'every day at 14:05' => ['5 14 * * *', 'chaque jour à 14h05'];
        yield 'daily alias' => ['@daily', 'chaque jour à 0h'];
        yield 'midnight alias' => ['@midnight', 'chaque jour à 0h'];
        yield 'surrounded by spaces' => [' 0  3 * * * ', 'chaque jour à 3h'];
        yield 'every monday' => ['0 3 * * 1', 'chaque lundi à 3h'];
        yield 'every saturday' => ['15 22 * * 6', 'chaque samedi à 22h15'];
        yield 'sunday as 0' => ['0 3 * * 0', 'chaque dimanche à 3h'];
        yield 'sunday as 7' => ['0 3 * * 7', 'chaque dimanche à 3h'];
        yield 'hourly alias' => ['@hourly', 'toutes les heures'];
        yield 'every hour on the hour' => ['0 * * * *', 'toutes les heures'];
        yield 'every hour at minute 15' => ['15 * * * *', 'toutes les heures'];
        yield 'every five minutes' => ['*/5 * * * *', null];
        yield 'several hours' => ['0 3,15 * * *', null];
        yield 'weekday range' => ['0 3 * * 1-5', null];
        yield 'weekday name' => ['0 3 * * mon', null];
        yield 'every hour on mondays' => ['0 * * * 1', null];
        yield 'day of month' => ['0 3 1 * *', null];
        yield 'month' => ['0 3 * 6 *', null];
        yield 'hour out of range' => ['0 24 * * *', null];
        yield 'minute out of range' => ['60 3 * * *', null];
        yield 'weekday out of range' => ['0 3 * * 8', null];
        yield 'four fields' => ['0 3 * *', null];
        yield 'invalid' => ['invalid', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('cronExpressionProvider')]
    public function testItDescribesTheCommonCronExpressionsAndNothingElse(string $cronExpression, ?string $expectedDescription): void
    {
        $this->assertSame($expectedDescription, ConfigurationBackupScheduleDescriber::describeInFrench($cronExpression));
    }
}
