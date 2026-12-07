<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Raised by a recording, taken once the response is sent or the command has finished, so the snapshots go to the backup destinations without delaying the save.
 */
final class BackupDestinationSynchronizationRequest implements ResetInterface
{
    private bool $requested = false;

    public function markAsRequested(): void
    {
        $this->requested = true;
    }

    /**
     * Clears the request, so a second call returns false until the next recording.
     */
    public function takeRequest(): bool
    {
        $wasRequested = $this->requested;
        $this->requested = false;

        return $wasRequested;
    }

    public function reset(): void
    {
        $this->requested = false;
    }
}
