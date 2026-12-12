<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceState;
use App\Model\GeolocationSourceStatus;
use App\Model\SourceStateTextSegment;
use DateTimeImmutable;
use LogicException;

final readonly class GeolocationSourceStatusDescriber
{
    private const int SECONDS_PER_MINUTE = 60;

    private const int SECONDS_PER_HOUR = 3600;

    private const int SECONDS_PER_DAY = 86400;

    public function determineState(?GeolocationSourceStatus $status): GeolocationSourceState
    {
        if (null === $status) {
            return GeolocationSourceState::NoPositionReceived;
        }

        if ($status->isFailing()) {
            return GeolocationSourceState::Failing;
        }

        if (null === $status->lastReceivedPosition) {
            return GeolocationSourceState::NoPositionReceived;
        }

        return GeolocationSourceState::Receiving;
    }

    public function describeInFrench(?GeolocationSourceStatus $status, DateTimeImmutable $now): string
    {
        $segmentTexts = array_map(
            static fn (SourceStateTextSegment $segment): string => $segment->text,
            $this->describeInFrenchSegments($status, $now),
        );

        return implode('', $segmentTexts);
    }

    /**
     * Each duration is its own segment, with the instant it counts from.
     *
     * @return list<SourceStateTextSegment>
     */
    public function describeInFrenchSegments(?GeolocationSourceStatus $status, DateTimeImmutable $now): array
    {
        if (null === $status) {
            return [new SourceStateTextSegment('Aucune position reçue')];
        }

        return match ($this->determineState($status)) {
            GeolocationSourceState::NoPositionReceived => [new SourceStateTextSegment('Aucune position reçue')],
            GeolocationSourceState::Receiving => $this->describeReceivedPositionInSegments($status, $now),
            GeolocationSourceState::Failing => $this->describeFailureInSegments($status, $now),
        };
    }

    public function describeElapsedTimeInFrench(DateTimeImmutable $since, DateTimeImmutable $now): string
    {
        $elapsedSeconds = max(0, $now->getTimestamp() - $since->getTimestamp());

        if ($elapsedSeconds < self::SECONDS_PER_MINUTE) {
            return "moins d'une minute";
        }

        if ($elapsedSeconds < self::SECONDS_PER_HOUR) {
            return sprintf('%d min', intdiv($elapsedSeconds, self::SECONDS_PER_MINUTE));
        }

        if ($elapsedSeconds < self::SECONDS_PER_DAY) {
            return sprintf('%d h', intdiv($elapsedSeconds, self::SECONDS_PER_HOUR));
        }

        return sprintf('%d j', intdiv($elapsedSeconds, self::SECONDS_PER_DAY));
    }

    /**
     * @return list<SourceStateTextSegment>
     */
    private function describeReceivedPositionInSegments(GeolocationSourceStatus $status, DateTimeImmutable $now): array
    {
        $receivedAt = $status->lastReceivedPosition?->dateTime;
        if (null === $receivedAt) {
            return [new SourceStateTextSegment('Position reçue')];
        }

        return [
            new SourceStateTextSegment('Position reçue il y a '),
            $this->describeElapsedTimeInSegment($receivedAt, $now),
        ];
    }

    /**
     * @return list<SourceStateTextSegment>
     */
    private function describeFailureInSegments(GeolocationSourceStatus $status, DateTimeImmutable $now): array
    {
        $failingSince = $status->failingSince ?? throw new LogicException('A failing source status always has a start date.');
        $failure = $status->lastFailure ?? throw new LogicException('A failing source status always has a cause.');

        $failureSegments = [
            new SourceStateTextSegment($failure->describeInFrench($status->lastFailureHttpStatusCode) . ' depuis '),
            $this->describeElapsedTimeInSegment($failingSince, $now),
        ];

        $lastReceivedAt = $status->lastReceivedPosition?->dateTime;
        if (null === $lastReceivedAt) {
            return $failureSegments;
        }

        return [
            ...$failureSegments,
            new SourceStateTextSegment(', dernière position il y a '),
            $this->describeElapsedTimeInSegment($lastReceivedAt, $now),
        ];
    }

    private function describeElapsedTimeInSegment(DateTimeImmutable $since, DateTimeImmutable $now): SourceStateTextSegment
    {
        return new SourceStateTextSegment($this->describeElapsedTimeInFrench($since, $now), $since);
    }
}
