<?php

declare(strict_types=1);

namespace App\Service;

final readonly class UnreadableGeolocatedObject
{
    public function __construct(
        public int $position,
        public string $name,
        public string $failureReason,
    ) {
    }
}
