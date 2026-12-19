<?php

declare(strict_types=1);

namespace App\Enum;

enum BackupDestinationFailureScope
{
    /**
     * Only one backup is affected, such as a file that cannot be read or a refused write: the other backups are still sent.
     */
    case Backup;

    /**
     * The sending server refused the address of one recipient: the e-mails of the other recipients can still be sent.
     */
    case Recipient;

    /**
     * Nothing more can be sent to the destination during this run.
     */
    case Destination;
}
