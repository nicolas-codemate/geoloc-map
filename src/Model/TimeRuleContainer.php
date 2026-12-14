<?php

declare(strict_types=1);


namespace App\Model;

use App\Service\FrenchHolidayCalculator;
use Stringable;
use Symfony\Component\Clock\DatePoint;

final readonly class TimeRuleContainer implements Stringable
{
    /**
     * @var TimeRule[]
     */
    private array $timeRules;

    public function __construct(
        private FrenchHolidayCalculator $calculator,
        TimeRule ...$timeRules,
    ) {
        $this->timeRules = $timeRules;
    }

    public function matches(DatePoint $date): bool
    {
        if (empty($this->timeRules)) {
            return true;
        }

        return $this->findDecidingTimeRule($date)?->isOpen($date) ?? false;
    }

    public function findDecidingTimeRule(DatePoint $date): ?TimeRule
    {
        foreach ($this->timeRules as $timeRule) {
            if ($timeRule->appliesTo($date, $this->calculator)) {
                return $timeRule;
            }
        }

        return null;
    }

    /**
     * @return list<TimeRule>
     */
    public function getTimeRules(): array
    {
        return array_values($this->timeRules);
    }

    public function __toString(): string
    {
        return implode(', ', array_map(static fn(TimeRule $timeRule) => (string)$timeRule, $this->timeRules));
    }
}

