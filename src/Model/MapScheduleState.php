<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\ScheduleStateReason;

final readonly class MapScheduleState
{
    /**
     * @param int|null $decidingRulePosition 0-based index of the deciding rule in the pivot format, set only for ScheduleStateReason::DecidingTimeRule
     */
    public function __construct(
        public bool $isOpen,
        public ScheduleStateReason $reason,
        public ?int $decidingRulePosition,
        public ?MapScheduleChange $nextChange,
    ) {
    }
}
