<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class SourceStateTextSegment
{
    /**
     * @param DateTimeImmutable|null $elapsedSince set when the text is a duration counted from this instant, so the browser can keep it up to date
     */
    public function __construct(
        public string $text,
        public ?DateTimeImmutable $elapsedSince = null,
    ) {
    }
}
