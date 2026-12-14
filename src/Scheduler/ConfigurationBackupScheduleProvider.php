<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Enum\ConfigurationStorageMode;
use App\Exception\InvalidBackupScheduleException;
use App\Exception\ScheduledConfigurationBackupUnavailableException;
use App\Scheduler\Message\RunScheduledConfigurationBackup;
use App\Service\ConfigurationBackupScheduleExpression;
use Closure;
use DateTimeImmutable;
use LogicException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

#[AsSchedule('configuration_backup')]
final readonly class ConfigurationBackupScheduleProvider implements ScheduleProviderInterface
{
    /**
     * @param Closure(): ConfigurationBackupScheduleExpression $configurationBackupScheduleExpressionProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]
        private string $configuredStorageModeValue,
        #[AutowireServiceClosure(ConfigurationBackupScheduleExpression::class)]
        private Closure $configurationBackupScheduleExpressionProvider,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Empty in json mode, so debug:scheduler keeps working there.
     *
     * @throws InvalidBackupScheduleException
     */
    public function getSchedule(): Schedule
    {
        if (!$this->storesConfigurationInDatabase()) {
            return new Schedule();
        }

        return (new Schedule())->add($this->buildRecurringMessage());
    }

    /**
     * @return array{string, DateTimeImmutable} the schedule expression and its first run after $after
     *
     * @throws ScheduledConfigurationBackupUnavailableException
     * @throws InvalidBackupScheduleException
     */
    public function findNextRun(DateTimeImmutable $after): array
    {
        $configurationBackupTrigger = $this->getConfigurationBackupTrigger();
        $nextRunAt = $configurationBackupTrigger->getNextRunDate($after)
            ?? throw new LogicException('A cron expression always has a next run date.');

        return [(string) $configurationBackupTrigger, $nextRunAt];
    }

    /**
     * @throws ScheduledConfigurationBackupUnavailableException
     * @throws InvalidBackupScheduleException
     */
    private function getConfigurationBackupTrigger(): TriggerInterface
    {
        if (!$this->storesConfigurationInDatabase()) {
            throw ScheduledConfigurationBackupUnavailableException::inJsonMode();
        }

        return $this->buildRecurringMessage()->getTrigger();
    }

    /**
     * @throws InvalidBackupScheduleException
     */
    private function buildRecurringMessage(): RecurringMessage
    {
        $scheduleExpression = ($this->configurationBackupScheduleExpressionProvider)()->resolve();
        // The cron is read in the time zone of the server: "0 3 * * *" runs at 03:00 in Europe/Paris, winter and summer.
        $serverTimeZone = $this->clock->now()->getTimezone();

        return RecurringMessage::cron($scheduleExpression, new RunScheduledConfigurationBackup(), $serverTimeZone);
    }

    private function storesConfigurationInDatabase(): bool
    {
        return ConfigurationStorageMode::fromEnvironmentValue($this->configuredStorageModeValue)->storesConfigurationInDatabase();
    }
}
