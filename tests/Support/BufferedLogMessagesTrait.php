<?php

declare(strict_types=1);

namespace App\Tests\Support;

trait BufferedLogMessagesTrait
{
    /**
     * For a test case that holds the BufferingLogger in $logger.
     *
     * @return list<string>
     */
    private function cleanLogMessages(string $logLevel): array
    {
        $logMessages = [];
        foreach ($this->logger->cleanLogs() as [$loggedLevel, $loggedMessage]) {
            if ($loggedLevel === $logLevel) {
                $logMessages[] = $loggedMessage;
            }
        }

        return $logMessages;
    }
}
