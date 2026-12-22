<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\Weekday;
use DateTimeImmutable;

/**
 * The week shown by the grid of the time rules page, with the weeks it can move to.
 */
final readonly class TimeRulesWeekNavigation
{
    private const int MAXIMUM_WEEKS_FROM_CURRENT_WEEK = 52;

    private const string DAY_FORMAT = 'Y-m-d';

    private function __construct(
        public DateTimeImmutable $mondayOfShownWeek,
        private DateTimeImmutable $mondayOfCurrentWeek,
        private DateTimeImmutable $earliestMonday,
        private DateTimeImmutable $latestMonday,
    ) {
    }

    /**
     * A date that is not a real day, or that falls outside the weeks the grid may show, gives the current week.
     *
     * @param string $requestedDay any day of the requested week, e.g. 2025-12-31
     */
    public static function forRequestedDay(string $requestedDay, DateTimeImmutable $now): self
    {
        $mondayOfCurrentWeek = self::findMondayOfCurrentWeek($now);
        $earliestMonday = $mondayOfCurrentWeek->modify(sprintf('-%d weeks', self::MAXIMUM_WEEKS_FROM_CURRENT_WEEK));
        $latestMonday = $mondayOfCurrentWeek->modify(sprintf('+%d weeks', self::MAXIMUM_WEEKS_FROM_CURRENT_WEEK));

        $mondayOfRequestedWeek = self::findMondayOfWeekContaining($requestedDay, $now);
        $isShowable = null !== $mondayOfRequestedWeek && $mondayOfRequestedWeek >= $earliestMonday && $mondayOfRequestedWeek <= $latestMonday;

        return new self(
            $isShowable ? $mondayOfRequestedWeek : $mondayOfCurrentWeek,
            $mondayOfCurrentWeek,
            $earliestMonday,
            $latestMonday,
        );
    }

    public function getShownMonday(): string
    {
        return $this->mondayOfShownWeek->format(self::DAY_FORMAT);
    }

    public function getPreviousMonday(): ?string
    {
        $previousMonday = $this->mondayOfShownWeek->modify('-1 week');

        return $previousMonday < $this->earliestMonday ? null : $previousMonday->format(self::DAY_FORMAT);
    }

    public function getNextMonday(): ?string
    {
        $nextMonday = $this->mondayOfShownWeek->modify('+1 week');

        return $nextMonday > $this->latestMonday ? null : $nextMonday->format(self::DAY_FORMAT);
    }

    public function isCurrentWeek(): bool
    {
        return $this->mondayOfShownWeek == $this->mondayOfCurrentWeek;
    }

    public function getEarliestDay(): string
    {
        return $this->earliestMonday->format(self::DAY_FORMAT);
    }

    public function getLatestDay(): string
    {
        return $this->latestMonday->modify('+6 days')->format(self::DAY_FORMAT);
    }

    private static function findMondayOfCurrentWeek(DateTimeImmutable $now): DateTimeImmutable
    {
        $dayInShownWeek = match (Weekday::from($now->format('l'))) {
            Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday, Weekday::Saturday => $now,
            // On Sunday only today is left in the current week: the grid already shows the next one.
            Weekday::Sunday => $now->modify('+1 day'),
        };

        return $dayInShownWeek->modify('monday this week')->setTime(0, 0);
    }

    private static function findMondayOfWeekContaining(string $requestedDay, DateTimeImmutable $now): ?DateTimeImmutable
    {
        // createFromFormat() throws on a null byte instead of refusing the date.
        if (str_contains($requestedDay, "\0")) {
            return null;
        }

        $day = DateTimeImmutable::createFromFormat('!' . self::DAY_FORMAT, $requestedDay, $now->getTimezone());
        if (false === $day || $day->format(self::DAY_FORMAT) !== $requestedDay) {
            return null;
        }

        return $day->modify('monday this week');
    }
}
