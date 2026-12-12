<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class ManualClosureReopeningReading
{
    public const string DATE_FIELD_NAME = 'reopensOnDate';

    public const string TIME_FIELD_NAME = 'reopensAtTime';

    private function __construct(
        public ?DateTimeImmutable $reopensAt,
        public ?string $refusalMessage,
        public ?string $refusedFieldName,
    ) {
    }

    public static function untilManualReopening(): self
    {
        return new self(null, null, null);
    }

    public static function reopeningAt(DateTimeImmutable $reopensAt): self
    {
        return new self($reopensAt, null, null);
    }

    public static function refused(string $refusalMessage, string $refusedFieldName): self
    {
        return new self(null, $refusalMessage, $refusedFieldName);
    }

    public function isRefused(): bool
    {
        return null !== $this->refusalMessage;
    }
}
