<?php

declare(strict_types=1);


namespace App\Model;

use App\Service\FrenchHolidayCalculator;
use Stringable;
use Symfony\Component\Clock\DatePoint;

final readonly class TimeRuleContainer implements Stringable
{
    /**
     * @param array<int, TimeRule> $timeRules keyed by the index of the rule in the pivot format, skipped rules leave a hole
     */
    public function __construct(
        private FrenchHolidayCalculator $calculator,
        private array $timeRules = [],
    ) {
    }

    public function matches(DatePoint $date): bool
    {
        if (empty($this->timeRules)) {
            return true;
        }

        return $this->findDecidingTimeRule($date)?->isOpen($date) ?? false;
    }

    /**
     * @return list<WallClockInterval> the minutes that the rules open on a day, before any clock change of that day
     */
    public function listOpenWallClockIntervals(DatePoint $startOfDay): array
    {
        if ([] === $this->timeRules) {
            return [WallClockInterval::wholeDay()];
        }

        return $this->findDecidingTimeRule($startOfDay)?->listOpenWallClockIntervals() ?? [];
    }

    public function findDecidingTimeRule(DatePoint $date): ?TimeRule
    {
        $decidingRulePosition = $this->findDecidingRulePosition($date);

        return null === $decidingRulePosition ? null : $this->timeRules[$decidingRulePosition];
    }

    /**
     * @return int|null 0-based index of the deciding rule in the pivot format
     */
    public function findDecidingRulePosition(DatePoint $date): ?int
    {
        foreach ($this->timeRules as $rulePosition => $timeRule) {
            if ($timeRule->appliesTo($date, $this->calculator)) {
                return $rulePosition;
            }
        }

        return null;
    }

    /**
     * @return array<int, TimeRule> keyed by the index of the rule in the pivot format, skipped rules leave a hole
     */
    public function getTimeRules(): array
    {
        return $this->timeRules;
    }

    public function __toString(): string
    {
        return implode(', ', array_map(static fn(TimeRule $timeRule) => (string)$timeRule, $this->timeRules));
    }
}

