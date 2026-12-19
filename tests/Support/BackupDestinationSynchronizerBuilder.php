<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\BackupDestinationAttemptRecorder;
use App\Service\BackupDestinationEmailSynchronizer;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationRemoteDirectorySynchronizer;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizationLock;
use App\Service\BackupDestinationSynchronizer;
use App\Service\BackupEmailRecipientLoop;
use App\Service\BackupEmailSender;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfiguredBackupDestinations;
use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

final class BackupDestinationSynchronizerBuilder
{
    /**
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     */
    public static function build(
        Closure $configuredBackupDestinationsProvider,
        ConfigurationBackupStore $configurationBackupStore,
        int $retentionCount,
        BackupDestinationFilesystemAdapterFactoryInterface $adapterFactory,
        BackupDestinationStatusStore $statusStore,
        BackupEmailSender $backupEmailSender,
        ClockInterface $clock,
        LoggerInterface $logger,
    ): BackupDestinationSynchronizer {
        $failureClassifier = new BackupDestinationFailureClassifier();
        $attemptRecorder = new BackupDestinationAttemptRecorder($failureClassifier, $clock, $logger);

        return new BackupDestinationSynchronizer(
            $configuredBackupDestinationsProvider,
            $configurationBackupStore,
            new BackupDestinationSynchronizationLock($configurationBackupStore, $clock),
            new ConfigurationBackupRetentionCount((string) $retentionCount),
            $statusStore,
            new BackupDestinationRemoteDirectorySynchronizer(
                $configurationBackupStore,
                $adapterFactory,
                $failureClassifier,
                $attemptRecorder,
                $clock,
                $logger,
            ),
            new BackupDestinationEmailSynchronizer(
                $configurationBackupStore,
                new BackupEmailRecipientLoop($failureClassifier),
                $attemptRecorder,
                $backupEmailSender,
                $clock,
                $logger,
            ),
            $attemptRecorder,
            $clock,
            $logger,
        );
    }
}
