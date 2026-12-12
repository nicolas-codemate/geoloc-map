<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\MapGeolocationSourcesState;

final readonly class MapGeolocationSourcesSummary
{
    /**
     * @param int $failingCount objects whose source fails
     * @param int $withoutPositionCount objects that are not failing and never received a position
     */
    public function __construct(
        public int $objectCount,
        public int $failingCount,
        public int $withoutPositionCount,
    ) {
    }

    public function determineState(): MapGeolocationSourcesState
    {
        if (0 === $this->objectCount) {
            return MapGeolocationSourcesState::NoObject;
        }

        if ($this->failingCount > 0) {
            return MapGeolocationSourcesState::Failing;
        }

        if ($this->withoutPositionCount === $this->objectCount) {
            return MapGeolocationSourcesState::NoPositionReceived;
        }

        if ($this->withoutPositionCount > 0) {
            return MapGeolocationSourcesState::PartlyReceived;
        }

        return MapGeolocationSourcesState::AllReceived;
    }

    public function describeInFrench(): string
    {
        return match ($this->determineState()) {
            MapGeolocationSourcesState::NoObject => 'Aucun objet',
            MapGeolocationSourcesState::Failing => 1 === $this->failingCount ? '1 source en échec' : sprintf('%d sources en échec', $this->failingCount),
            MapGeolocationSourcesState::NoPositionReceived => 'Aucune position reçue',
            MapGeolocationSourcesState::PartlyReceived => 1 === $this->withoutPositionCount ? '1 objet sans position' : sprintf('%d objets sans position', $this->withoutPositionCount),
            MapGeolocationSourcesState::AllReceived => 'Positions reçues',
        };
    }
}
