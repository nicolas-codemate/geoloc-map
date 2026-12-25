<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Attributes\After;

/**
 * For a test case that holds the BufferingLogger in $logger.
 */
trait BufferedLogMessagesTrait
{
    /**
     * A BufferingLogger prints the logs it still holds when it is destroyed. A skipped test has no logger.
     */
    #[After]
    protected function discardBufferedLogs(): void
    {
        if (isset($this->logger)) {
            $this->logger->cleanLogs();
        }
    }

    /**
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
