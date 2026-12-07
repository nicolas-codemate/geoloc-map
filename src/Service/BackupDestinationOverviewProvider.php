<?php

declare(strict_types=1);

namespace App\Service;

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

        $statusesByDescribedDestination = $this->backupDestinationStatusStore->findAll();

        $overviews = [];
        foreach ($destinations as $destination) {
            $overviews[] = new BackupDestinationOverview(
                position: $destination->position,
                type: $destination->type,
                displayedHost: $destination->displayedHost,
                displayedPath: $destination->displayedPath,
                status: $statusesByDescribedDestination[$destination->describe()] ?? null,
            );
        }

        return $overviews;
    }
}
