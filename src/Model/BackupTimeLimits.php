<?php

declare(strict_types=1);

namespace App\Model;

final class BackupTimeLimits
{
    // The send that follows a save runs at the end of a web request: it must not keep the worker for long.
    public const int TIME_BUDGET_AFTER_RECORDING_IN_SECONDS = 10;

    // One S3 request, or one e-mail from the connection to QUIT. It stays under the time budget after a recording.
    public const int LONGEST_OPERATION_IN_SECONDS = 8;

    // SFTP: each wait for a packet of the server. S3: the time without any data received.
    public const int CONNECTION_TIMEOUT_IN_SECONDS = 5;

    // phpseclib takes up to 17 s to decrypt a private key protected by a passphrase.
    public const int PRIVATE_KEY_DECRYPTION_IN_SECONDS = 17;

    private const int TIME_LIMIT_MARGIN_IN_SECONDS = 25;

    // The budget, one operation started just before it ends, a private key to decrypt, and a margin for the rest.
    public const int TIME_LIMIT_OF_A_RUN_WITH_A_BUDGET_IN_SECONDS = self::TIME_BUDGET_AFTER_RECORDING_IN_SECONDS
        + self::LONGEST_OPERATION_IN_SECONDS
        + self::PRIVATE_KEY_DECRYPTION_IN_SECONDS
        + self::TIME_LIMIT_MARGIN_IN_SECONDS;

    // A run that waits outlasts a run with a budget, the longest one that can hold the lock.
    public const int DESTINATION_SYNCHRONIZATION_LOCK_MAXIMUM_WAIT_IN_SECONDS = self::TIME_LIMIT_OF_A_RUN_WITH_A_BUDGET_IN_SECONDS;

    public const int CONFIGURATION_BACKUP_LOCK_MAXIMUM_WAIT_IN_SECONDS = 5;

    public const int SCHEDULED_RUN_LOCK_MAXIMUM_WAIT_IN_SECONDS = self::CONFIGURATION_BACKUP_LOCK_MAXIMUM_WAIT_IN_SECONDS;

    public const float LOCK_POLLING_INTERVAL_IN_SECONDS = 0.1;
}
