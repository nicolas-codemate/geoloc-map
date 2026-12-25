<?php

declare(strict_types=1);

namespace App\Enum;

enum ScheduleStateReason: string
{
    case NoTimeRule = 'no_time_rule';
    case NoApplicableTimeRule = 'no_applicable_time_rule';
    case DecidingTimeRule = 'deciding_time_rule';
    case ManualClosure = 'manual_closure';
}
