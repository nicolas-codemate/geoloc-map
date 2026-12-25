<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\ScheduleStateReason;

/**
 * $manualClosure is set exactly when $reason is ScheduleStateReason::ManualClosure, and $decidingRulePosition
 * exactly when it is ScheduleStateReason::DecidingTimeRule.
 */
final readonly class MapScheduleState
{
    /**
     * @param int|null $decidingRulePosition 0-based index of the deciding rule in the pivot format
     */
    private function __construct(
        public bool $isOpen,
        public ScheduleStateReason $reason,
        public ?int $decidingRulePosition,
        public ?MapScheduleChange $nextChange,
        public ?ManualClosure $manualClosure,
    ) {
    }

    public static function closedManually(ManualClosure $manualClosure): self
    {
        return new self(false, ScheduleStateReason::ManualClosure, null, null, $manualClosure);
    }

    public static function withoutTimeRule(bool $isOpen): self
    {
        return new self($isOpen, ScheduleStateReason::NoTimeRule, null, null, null);
    }

    public static function withoutApplicableTimeRule(bool $isOpen, ?MapScheduleChange $nextChange): self
    {
        return new self($isOpen, ScheduleStateReason::NoApplicableTimeRule, null, $nextChange, null);
    }

    public static function decidedByTimeRule(bool $isOpen, int $decidingRulePosition, ?MapScheduleChange $nextChange): self
    {
        return new self($isOpen, ScheduleStateReason::DecidingTimeRule, $decidingRulePosition, $nextChange, null);
    }
}
