<?php

declare(strict_types=1);

namespace App\Twig;

final readonly class FormErrorSummaryEntry
{
    public function __construct(
        public string $targetId,
        public string $text,
    ) {
    }
}
