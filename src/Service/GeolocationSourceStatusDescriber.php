<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceState;
use App\Model\GeolocationSourceStatus;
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
        if (null === $status) {
            return 'Aucune position reçue';
        }

        return match ($this->determineState($status)) {
            GeolocationSourceState::NoPositionReceived => 'Aucune position reçue',
            GeolocationSourceState::Receiving => $this->describeReceivedPosition($status, $now),
            GeolocationSourceState::Failing => $this->describeFailure($status, $now),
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

    private function describeReceivedPosition(GeolocationSourceStatus $status, DateTimeImmutable $now): string
    {
        $receivedAt = $status->lastReceivedPosition?->dateTime;
        if (null === $receivedAt) {
            return 'Position reçue';
        }

        return sprintf('Position reçue il y a %s', $this->describeElapsedTimeInFrench($receivedAt, $now));
    }

    private function describeFailure(GeolocationSourceStatus $status, DateTimeImmutable $now): string
    {
        $failingSince = $status->failingSince ?? throw new LogicException('A failing source status always has a start date.');
        $failure = $status->lastFailure ?? throw new LogicException('A failing source status always has a cause.');

        $failureSentence = sprintf(
            '%s depuis %s',
            $failure->describeInFrench($status->lastFailureHttpStatusCode),
            $this->describeElapsedTimeInFrench($failingSince, $now),
        );

        $lastReceivedAt = $status->lastReceivedPosition?->dateTime;
        if (null === $lastReceivedAt) {
            return $failureSentence;
        }

        return sprintf('%s, dernière position il y a %s', $failureSentence, $this->describeElapsedTimeInFrench($lastReceivedAt, $now));
    }
}
