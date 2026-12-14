<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\DayMatcherType;
use App\Enum\FrenchDateFormat;
use App\Enum\FrenchHoliday;
use App\Enum\Weekday;
use App\Exception\InvalidDayMatcherException;
use App\Service\FrenchHolidayCalculator;
use LogicException;
use Stringable;
use Symfony\Component\Clock\DatePoint;

final readonly class DayMatcher implements Stringable
{
    public const string FIXED_MONTH_DAY_PATTERN = '/^\d{2}-\d{2}$/';

    public const string FULL_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    public const string ALL_FRENCH_HOLIDAYS_KEYWORD = 'french_holidays';

    private function __construct(
        private DayMatcherType $type,
        private ?Weekday $weekday = null,
        private ?string $fixedMonthDay = null,
        private ?string $fullDate = null,
        private ?FrenchHoliday $holiday = null,
    ) {
    }

    public static function fromString(string $day): self
    {
        $day = trim($day);

        if (strtolower($day) === self::ALL_FRENCH_HOLIDAYS_KEYWORD) {
            return new self(DayMatcherType::AllFrenchHolidays);
        }

        if (preg_match(self::FULL_DATE_PATTERN, $day)) {
            return new self(DayMatcherType::FullDate, fullDate: $day);
        }

        if (preg_match(self::FIXED_MONTH_DAY_PATTERN, $day)) {
            return new self(DayMatcherType::FixedMonthDay, fixedMonthDay: $day);
        }

        $holiday = FrenchHoliday::fromKeyword($day);
        if ($holiday !== null) {
            return new self(DayMatcherType::Holiday, holiday: $holiday);
        }

        $weekday = Weekday::tryFrom(ucfirst(strtolower($day)));
        if ($weekday !== null) {
            return new self(DayMatcherType::DayOfWeek, weekday: $weekday);
        }

        throw new InvalidDayMatcherException(sprintf(
            "Invalid day format: '%s'. Expected formats: day name (Monday), MM-DD (05-01), YYYY-MM-DD (2025-12-25), holiday keyword (labor_day), or '%s' for all French public holidays",
            $day,
            self::ALL_FRENCH_HOLIDAYS_KEYWORD,
        ));
    }

    public function getType(): DayMatcherType
    {
        return $this->type;
    }

    public function getWeekday(): Weekday
    {
        return $this->weekday ?? throw new LogicException(sprintf('A day matcher of type %s has no weekday.', $this->type->name));
    }

    public function getHoliday(): FrenchHoliday
    {
        return $this->holiday ?? throw new LogicException(sprintf('A day matcher of type %s has no holiday.', $this->type->name));
    }

    public function getFixedMonthDay(): string
    {
        return $this->fixedMonthDay ?? throw new LogicException(sprintf('A day matcher of type %s has no fixed month day.', $this->type->name));
    }

    public function getFullDate(): string
    {
        return $this->fullDate ?? throw new LogicException(sprintf('A day matcher of type %s has no full date.', $this->type->name));
    }

    public function designatesAnExistingDate(): bool
    {
        return match ($this->type) {
            DayMatcherType::FixedMonthDay => $this->isExistingFixedMonthDay($this->getFixedMonthDay()),
            DayMatcherType::FullDate => $this->isExistingFullDate($this->getFullDate()),
            DayMatcherType::DayOfWeek, DayMatcherType::Holiday, DayMatcherType::AllFrenchHolidays => true,
        };
    }

    public function matches(DatePoint $date, FrenchHolidayCalculator $calculator): bool
    {
        return match ($this->type) {
            DayMatcherType::DayOfWeek => $date->format('l') === $this->getWeekday()->value,
            DayMatcherType::FixedMonthDay => $date->format('m-d') === $this->getFixedMonthDay(),
            DayMatcherType::FullDate => $date->format('Y-m-d') === $this->getFullDate(),
            DayMatcherType::Holiday => $this->matchesHoliday($date, $calculator),
            DayMatcherType::AllFrenchHolidays => $this->matchesAnyHoliday($date, $calculator),
        };
    }

    /**
     * @return string|null the name shown for a day this matcher cites by a date or a holiday, null for a weekday
     */
    public function nameParticularDay(DatePoint $day, FrenchHolidayCalculator $calculator): ?string
    {
        return match ($this->type) {
            DayMatcherType::DayOfWeek => null,
            DayMatcherType::Holiday, DayMatcherType::AllFrenchHolidays => $calculator->isHoliday($day)?->getFrenchLabel(),
            DayMatcherType::FixedMonthDay => FrenchDateFormat::DayAndMonth->formatPivotDate($this->getFixedMonthDay()),
            DayMatcherType::FullDate => FrenchDateFormat::DayMonthAndYear->formatPivotDate($this->getFullDate()),
        };
    }

    private function isExistingFixedMonthDay(string $fixedMonthDay): bool
    {
        [$month, $day] = explode('-', $fixedMonthDay);

        // 2000 is a leap year, so 02-29 is accepted as a fixed month day
        return checkdate((int) $month, (int) $day, 2000);
    }

    private function isExistingFullDate(string $fullDate): bool
    {
        [$year, $month, $day] = explode('-', $fullDate);

        return checkdate((int) $month, (int) $day, (int) $year);
    }

    private function matchesAnyHoliday(DatePoint $date, FrenchHolidayCalculator $calculator): bool
    {
        return $calculator->isHoliday($date) !== null;
    }

    private function matchesHoliday(DatePoint $date, FrenchHolidayCalculator $calculator): bool
    {
        $year = (int) $date->format('Y');
        $holidayDate = $calculator->getHolidayDate($this->getHoliday(), $year);

        return $holidayDate->format('Y-m-d') === $date->format('Y-m-d');
    }

    public function __toString(): string
    {
        return match ($this->type) {
            DayMatcherType::DayOfWeek => $this->getWeekday()->value,
            DayMatcherType::FixedMonthDay => $this->getFixedMonthDay(),
            DayMatcherType::FullDate => $this->getFullDate(),
            DayMatcherType::Holiday => $this->getHoliday()->getKeyword(),
            DayMatcherType::AllFrenchHolidays => self::ALL_FRENCH_HOLIDAYS_KEYWORD,
        };
    }
}
