<?php

declare(strict_types=1);

namespace App\Enum;

enum GeolocationSourceState: string
{
    case NoPositionReceived = 'no_position_received';
    case Receiving = 'receiving';
    case Failing = 'failing';

    public function getCssModifier(): string
    {
        return match ($this) {
            self::NoPositionReceived => 'waiting',
            self::Receiving => 'receiving',
            self::Failing => 'failing',
        };
    }
}
