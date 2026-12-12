<?php

declare(strict_types=1);

namespace App\Enum;

enum MapGeolocationSourcesState: string
{
    case NoObject = 'no_object';
    case Failing = 'failing';
    case NoPositionReceived = 'no_position_received';
    case PartlyReceived = 'partly_received';
    case AllReceived = 'all_received';

    public function getCssModifier(): string
    {
        $matchingObjectSourceState = match ($this) {
            self::NoObject, self::NoPositionReceived, self::PartlyReceived => GeolocationSourceState::NoPositionReceived,
            self::Failing => GeolocationSourceState::Failing,
            self::AllReceived => GeolocationSourceState::Receiving,
        };

        return $matchingObjectSourceState->getCssModifier();
    }
}
