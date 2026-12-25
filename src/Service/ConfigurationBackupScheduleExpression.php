<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\InvalidBackupScheduleException;
use Cron\CronExpression;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolved and checked by the scheduler only, so an invalid GEOLOC_BACKUP_SCHEDULE never stops the website.
 */
final readonly class ConfigurationBackupScheduleExpression
{
    public function __construct(
        #[Autowire(env: 'GEOLOC_BACKUP_SCHEDULE')]
        private string $configuredScheduleExpression,
    ) {
    }

    /**
     * @throws InvalidBackupScheduleException
     */
    public function resolve(): string
    {
        $trimmedScheduleExpression = trim($this->configuredScheduleExpression);

        if (!CronExpression::isValidExpression($trimmedScheduleExpression)) {
            throw InvalidBackupScheduleException::notACronExpression($this->configuredScheduleExpression);
        }

        try {
            (new CronExpression($trimmedScheduleExpression))->getNextRunDate();
        } catch (RuntimeException) {
            throw InvalidBackupScheduleException::neverRuns($this->configuredScheduleExpression);
        }

        return $trimmedScheduleExpression;
    }
}
