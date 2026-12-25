<?php

declare(strict_types=1);

namespace App\Exception;

use App\Model\BackupDestinationTimeBudget;
use RuntimeException;

class BackupDestinationTimeBudgetSpentException extends RuntimeException
{
    public function __construct(public readonly BackupDestinationTimeBudget $timeBudget)
    {
        parent::__construct(sprintf('The time budget of %d s of the backup destination synchronization is spent.', $timeBudget->seconds));
    }
}
