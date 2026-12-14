<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\GeolocationSourceFailure;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class GeolocationSourceStatus
{
    /**
     * @param Coordinates|null $lastReceivedPosition its date is the reception date
     * @param DateTimeImmutable|null $failingSince null when the last call succeeded
     * @param GeolocationSourceFailure|null $lastFailure null when $failingSince is null, set otherwise
     * @param int|null $lastFailureHttpStatusCode set only for a failure caused by an HTTP status
     */
    public function __construct(
        public ?Coordinates $lastReceivedPosition,
        public ?DateTimeImmutable $failingSince,
        public ?GeolocationSourceFailure $lastFailure,
        public ?int $lastFailureHttpStatusCode,
    ) {
        $hasFailingSince = null !== $failingSince;
        $hasLastFailure = null !== $lastFailure;
        if ($hasFailingSince !== $hasLastFailure) {
            throw new InvalidArgumentException('A geolocation source failure has both a start date and a cause, or neither.');
        }
    }

    public static function noPositionReceived(): self
    {
        return new self(null, null, null, null);
    }

    public function withReceivedPosition(Coordinates $receivedPosition): self
    {
        return new self($receivedPosition, null, null, null);
    }

    public function withFailure(DateTimeImmutable $failedAt, GeolocationSourceFailure $failure, ?int $httpStatusCode): self
    {
        $failingSince = $this->failingSince ?? $failedAt;

        return new self($this->lastReceivedPosition, $failingSince, $failure, $httpStatusCode);
    }

    public function isFailing(): bool
    {
        return null !== $this->failingSince;
    }

    public function showsTheSameStateAs(self $otherStatus): bool
    {
        if ($this->isFailing() !== $otherStatus->isFailing()) {
            return false;
        }

        if ($this->isFailing()) {
            return $this->lastFailure === $otherStatus->lastFailure
                && $this->lastFailureHttpStatusCode === $otherStatus->lastFailureHttpStatusCode;
        }

        return (null !== $this->lastReceivedPosition) === (null !== $otherStatus->lastReceivedPosition);
    }
}
