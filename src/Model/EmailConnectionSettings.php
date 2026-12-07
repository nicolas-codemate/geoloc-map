<?php

declare(strict_types=1);

namespace App\Model;

final readonly class EmailConnectionSettings
{
    /**
     * @param list<string> $recipientAddresses lowercased and sorted, so the same recipients in another order give the same destination
     */
    public function __construct(
        public array $recipientAddresses,
        public string $senderAddress,
    ) {
    }
}
