<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationType;
use App\Exception\InvalidBackupDestinationException;
use App\Model\BackupDestinationOverview;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

final readonly class BackupDestinationOverviewProvider
{
    /**
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     */
    public function __construct(
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private Closure $configuredBackupDestinationsProvider,
        private BackupDestinationStatusStore $backupDestinationStatusStore,
    ) {
    }

    /**
     * @return list<BackupDestinationOverview> in configuration order
     *
     * @throws InvalidBackupDestinationException
     */
    public function listOverviews(): array
    {
        $destinations = ($this->configuredBackupDestinationsProvider)()->resolve();
        if ([] === $destinations) {
            return [];
        }

        $statusesByStatusFileKey = $this->backupDestinationStatusStore->findAll();

        $overviews = [];
        foreach ($destinations as $destination) {
            $storedStatus = $statusesByStatusFileKey[$destination->getStatusFileKey()] ?? null;
            $overviews[] = new BackupDestinationOverview(
                position: $destination->position,
                type: $destination->type,
                frenchLabel: $destination->getFrenchLabel(),
                status: match ($destination->type) {
                    BackupDestinationType::Email => $storedStatus?->withOnlyRecipients($destination->getEmailRecipientAddresses()),
                    BackupDestinationType::Sftp,
                    BackupDestinationType::S3 => $storedStatus,
                },
            );
        }

        return $overviews;
    }
}
