<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;

/**
 * Writes each warning about a map configuration once per process: a database map is read again for each visitor and each refresh.
 */
final class MapConfigurationWarningLogger
{
    /**
     * Hashes only: a warning can quote a configured value, which must not stay in memory.
     *
     * @var array<string, true>
     */
    private array $writtenWarningHashes = [];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function logOnce(string $warning, string $mapName): void
    {
        $warningHash = hash('sha256', $warning);
        if (isset($this->writtenWarningHashes[$warningHash])) {
            return;
        }

        $this->logger->warning($warning, ['map_name' => $mapName]);
        $this->writtenWarningHashes[$warningHash] = true;
    }
}
