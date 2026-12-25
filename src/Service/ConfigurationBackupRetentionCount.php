<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\InvalidBackupRetentionCountException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Inject it through a service closure: GEOLOC_BACKUP_RETENTION_COUNT is then resolved, and checked, in database mode only.
 */
final readonly class ConfigurationBackupRetentionCount
{
    // At least 2: a restore writes a backup before and one after, and 1 would delete the first one at once.
    private const string ACCEPTED_RETENTION_COUNT_PATTERN = '/^(?:[2-9]|[1-9]\d{1,8})\z/';

    public function __construct(
        #[Autowire(env: 'GEOLOC_BACKUP_RETENTION_COUNT')]
        private string $configuredRetentionCount,
    ) {
    }

    /**
     * @throws InvalidBackupRetentionCountException
     */
    public function resolve(): int
    {
        $trimmedRetentionCount = trim($this->configuredRetentionCount);

        if (1 !== preg_match(self::ACCEPTED_RETENTION_COUNT_PATTERN, $trimmedRetentionCount)) {
            throw InvalidBackupRetentionCountException::notAWholeNumberOfAtLeastTwo($this->configuredRetentionCount);
        }

        return (int) $trimmedRetentionCount;
    }
}
