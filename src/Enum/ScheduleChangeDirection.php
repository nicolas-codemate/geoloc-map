<?php

declare(strict_types=1);

namespace App\Enum;

enum ScheduleChangeDirection: string
{
    case Opening = 'opening';
    case Closing = 'closing';
}
