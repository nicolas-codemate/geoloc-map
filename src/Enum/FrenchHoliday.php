<?php

declare(strict_types=1);

namespace App\Enum;

enum FrenchHoliday: string
{
    case NewYear = 'new_year';
    case EasterMonday = 'easter_monday';
    case LaborDay = 'labor_day';
    case VictoryDay = 'victory_day';
    case Ascension = 'ascension';
    case WhitMonday = 'whit_monday';
    case BastilleDay = 'bastille_day';
    case Assumption = 'assumption';
    case AllSaints = 'all_saints';
    case Armistice = 'armistice';
    case Christmas = 'christmas';

    public function getKeyword(): string
    {
        return $this->value;
    }

    public function isFixedDate(): bool
    {
        return match ($this) {
            self::EasterMonday, self::Ascension, self::WhitMonday => false,
            default => true,
        };
    }

    public function getFixedMonthDay(): ?string
    {
        return match ($this) {
            self::NewYear => '01-01',
            self::LaborDay => '05-01',
            self::VictoryDay => '05-08',
            self::BastilleDay => '07-14',
            self::Assumption => '08-15',
            self::AllSaints => '11-01',
            self::Armistice => '11-11',
            self::Christmas => '12-25',
            default => null,
        };
    }

    public function getFixedWeekday(): ?Weekday
    {
        return match ($this) {
            self::EasterMonday, self::WhitMonday => Weekday::Monday,
            self::Ascension => Weekday::Thursday,
            self::NewYear,
            self::LaborDay,
            self::VictoryDay,
            self::BastilleDay,
            self::Assumption,
            self::AllSaints,
            self::Armistice,
            self::Christmas => null,
        };
    }

    public function getName(): string
    {
        return match ($this) {
            self::NewYear => 'New Year\'s Day',
            self::EasterMonday => 'Easter Monday',
            self::LaborDay => 'Labor Day',
            self::VictoryDay => 'Victory in Europe Day',
            self::Ascension => 'Ascension Day',
            self::WhitMonday => 'Whit Monday',
            self::BastilleDay => 'Bastille Day',
            self::Assumption => 'Assumption of Mary',
            self::AllSaints => 'All Saints\' Day',
            self::Armistice => 'Armistice Day',
            self::Christmas => 'Christmas',
        };
    }

    public function getFrenchName(): string
    {
        return match ($this) {
            self::NewYear => 'Jour de l\'an',
            self::EasterMonday => 'Lundi de Pâques',
            self::LaborDay => 'Fête du Travail',
            self::VictoryDay => 'Victoire 1945',
            self::Ascension => 'Ascension',
            self::WhitMonday => 'Lundi de Pentecôte',
            self::BastilleDay => 'Fête nationale',
            self::Assumption => 'Assomption',
            self::AllSaints => 'Toussaint',
            self::Armistice => 'Armistice 1918',
            self::Christmas => 'Noël',
        };
    }

    public static function fromKeyword(string $keyword): ?self
    {
        return self::tryFrom(strtolower($keyword));
    }

    /**
     * @return array<FrenchHoliday>
     */
    public static function all(): array
    {
        return self::cases();
    }

    /**
     * @param list<FrenchHoliday> $holidays
     *
     * @return list<FrenchHoliday>
     */
    public static function inCalendarOrder(array $holidays): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (FrenchHoliday $holiday): bool => in_array($holiday, $holidays, true),
        ));
    }

    /**
     * @param list<FrenchHoliday> $holidays
     */
    public static function areAllIncluded(array $holidays): bool
    {
        return count(self::inCalendarOrder($holidays)) === count(self::cases());
    }
}
