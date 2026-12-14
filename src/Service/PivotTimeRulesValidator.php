<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotReadingMode;
use App\Model\PivotMessages;
use App\Validator\ExistingTimeRuleDays;
use App\Validator\TimeRuleDaysRequirements;
use App\Validator\TimeSlotsRequirements;

/**
 * Reads the time rules of one map in GEOLOC_OBJECTS. The tolerant reading drops an invalid day, slot or rule, and
 * replaces the bounds that json mode compared as text by the minutes they open.
 */
final readonly class PivotTimeRulesValidator
{
    public const string TIME_RULE_IGNORED_MESSAGE = 'La règle est ignorée.';

    private const array TIME_RULE_KEYS = ['days', 'startTime', 'endTime', 'timeSlots'];

    private const array LEGACY_TIME_RULE_KEYS = ['start', 'end'];

    private const string TIME_RULES_NOT_A_LIST_MESSAGE = 'les règles horaires doivent être une liste.';

    private const string TIME_RULE_NOT_AN_OBJECT_MESSAGE = 'la règle horaire doit être un objet JSON.';

    private const string TIME_SLOTS_NOT_A_LIST_MESSAGE = 'les créneaux doivent être une liste.';

    private const string DAY_IGNORED_MESSAGE = 'Le jour est ignoré.';

    private const string TIME_SLOT_IGNORED_MESSAGE = 'Le créneau est ignoré.';

    private const string TIME_RULES_IGNORED_MESSAGE = 'Les règles horaires sont ignorées.';

    private PivotSingleTimeSlotReader $singleTimeSlotReader;

    public function __construct(
        private PivotValueChecker $valueChecker,
    ) {
        $this->singleTimeSlotReader = new PivotSingleTimeSlotReader($valueChecker);
    }

    /**
     * @param mixed $timeRules the "time_ranges" value of one map in pivot format, null when the map has none
     *
     * @return array<int, array<string, mixed>> keyed by the index of the rule, a rule dropped by the tolerant reading leaves a hole
     */
    public function readTimeRules(mixed $timeRules, string $timeRulesPath, PivotMessages $messages, PivotReadingMode $readingMode): array
    {
        if (null === $timeRules) {
            return [];
        }

        if (!is_array($timeRules) || !array_is_list($timeRules)) {
            $messages->addErrorOrWarning($readingMode, $timeRulesPath, self::TIME_RULES_NOT_A_LIST_MESSAGE, self::TIME_RULES_IGNORED_MESSAGE);

            return [];
        }

        $normalizedTimeRules = [];
        foreach ($timeRules as $timeRuleIndex => $timeRule) {
            $normalizedTimeRule = $this->readTimeRule($timeRule, sprintf('%s[%d]', $timeRulesPath, $timeRuleIndex), $messages, $readingMode);
            if (null !== $normalizedTimeRule) {
                $normalizedTimeRules[$timeRuleIndex] = $normalizedTimeRule;
            }
        }

        return $normalizedTimeRules;
    }

    /**
     * @return array<string, mixed>|null null when the tolerant reading drops the rule
     */
    private function readTimeRule(mixed $timeRule, string $timeRulePath, PivotMessages $messages, PivotReadingMode $readingMode): ?array
    {
        if (!PivotValueChecker::isJsonObject($timeRule)) {
            $messages->addErrorOrWarning($readingMode, $timeRulePath, self::TIME_RULE_NOT_AN_OBJECT_MESSAGE, self::TIME_RULE_IGNORED_MESSAGE);

            return match ($readingMode) {
                PivotReadingMode::Strict => [],
                PivotReadingMode::Tolerant => null,
            };
        }

        $normalizedTimeRule = $this->warnAboutLegacyAndUnknownTimeRuleKeys($timeRule, $timeRulePath, $messages);

        $days = $normalizedTimeRule['days'] ?? match ($readingMode) {
            // Absent days: the import says "choose at least one day", json mode says "the days must be a list".
            PivotReadingMode::Strict => [],
            PivotReadingMode::Tolerant => null,
        };
        $keptDays = $this->readDays($days, $timeRulePath . '.days', $messages, $readingMode);
        if (null !== $keptDays) {
            $normalizedTimeRule['days'] = $keptDays;
        }

        $ruleIsDropped = match ($readingMode) {
            // The import goes on to the slots, so one file reports the errors of its days and of its slots together.
            PivotReadingMode::Strict => false,
            PivotReadingMode::Tolerant => null === $keptDays,
        };
        if ($ruleIsDropped) {
            return null;
        }

        if (array_key_exists('timeSlots', $timeRule)) {
            return $this->readTimeRuleWithTimeSlots($timeRule['timeSlots'], $normalizedTimeRule, $timeRulePath, $messages, $readingMode);
        }

        return $this->singleTimeSlotReader->readTimeRuleWithSingleSlot($normalizedTimeRule, $timeRulePath, $messages, $readingMode);
    }

    /**
     * @param array<mixed> $timeRule
     *
     * @return array<string, mixed> the known keys of the rule that hold a value
     */
    private function warnAboutLegacyAndUnknownTimeRuleKeys(array $timeRule, string $timeRulePath, PivotMessages $messages): array
    {
        $usesLegacyKeys = array_any(self::LEGACY_TIME_RULE_KEYS, static fn(string $legacyKey): bool => array_key_exists($legacyKey, $timeRule));
        if ($usesLegacyKeys) {
            $messages->addWarning(
                $timeRulePath,
                'les clés « start » et « end » sont ignorées : utilisez « startTime » et « endTime » (erreur d\'une ancienne version du fichier d\'exemple).',
            );
        }

        $this->valueChecker->warnAboutUnknownKeys($timeRule, [...self::TIME_RULE_KEYS, ...self::LEGACY_TIME_RULE_KEYS], $timeRulePath, $messages);

        return PivotValueChecker::keepKnownKeysWithAValue($timeRule, self::TIME_RULE_KEYS);
    }

    /**
     * The import keeps the days as written and reports each invalid one, the tolerant reading keeps the valid days only.
     *
     * @return list<mixed>|null the days the rule keeps, null when no day is left
     */
    private function readDays(mixed $days, string $daysPath, PivotMessages $messages, PivotReadingMode $readingMode): ?array
    {
        if (!is_array($days) || !array_is_list($days)) {
            $messages->addErrorOrWarning($readingMode, $daysPath, TimeRuleDaysRequirements::NOT_A_LIST_MESSAGE, self::TIME_RULE_IGNORED_MESSAGE);

            return null;
        }

        $validDays = [];
        foreach ($days as $dayIndex => $day) {
            $dayIsValid = $this->valueChecker->reportViolationsAsErrorsOrWarning(
                $readingMode,
                [$day],
                new ExistingTimeRuleDays(),
                sprintf('%s[%d]', $daysPath, $dayIndex),
                $messages,
                self::DAY_IGNORED_MESSAGE,
            );
            if ($dayIsValid) {
                $validDays[] = $day;
            }
        }

        $keptDays = match ($readingMode) {
            PivotReadingMode::Strict => $days,
            PivotReadingMode::Tolerant => $validDays,
        };
        if ([] === $keptDays) {
            $this->valueChecker->reportViolationsAsErrorsOrWarning(
                $readingMode,
                $keptDays,
                new TimeRuleDaysRequirements(),
                $daysPath,
                $messages,
                self::TIME_RULE_IGNORED_MESSAGE,
            );

            return null;
        }

        return $keptDays;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>|null null when the tolerant reading drops the rule
     */
    private function readTimeRuleWithTimeSlots(
        mixed $timeSlots,
        array $normalizedTimeRule,
        string $timeRulePath,
        PivotMessages $messages,
        PivotReadingMode $readingMode,
    ): ?array {
        $normalizedTimeRule = self::dropBoundsNextToTimeSlots($normalizedTimeRule, $timeRulePath, $messages);
        $timeSlotsPath = $timeRulePath . '.timeSlots';

        if (!is_array($timeSlots) || !array_is_list($timeSlots)) {
            $messages->addErrorOrWarning($readingMode, $timeSlotsPath, self::TIME_SLOTS_NOT_A_LIST_MESSAGE, self::TIME_RULE_IGNORED_MESSAGE);

            return match ($readingMode) {
                PivotReadingMode::Strict => [...$normalizedTimeRule, 'timeSlots' => []],
                PivotReadingMode::Tolerant => null,
            };
        }

        $keptTimeSlots = match ($readingMode) {
            PivotReadingMode::Strict => $this->validateEveryTimeSlot($timeSlots, $timeSlotsPath, $messages),
            PivotReadingMode::Tolerant => $this->keepTimeSlotsThatFitTogether($timeSlots, $timeSlotsPath, $messages),
        };
        if (null === $keptTimeSlots) {
            return null;
        }

        $normalizedTimeRule['timeSlots'] = $keptTimeSlots;

        return $normalizedTimeRule;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>
     */
    private static function dropBoundsNextToTimeSlots(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): array
    {
        if (array_key_exists('startTime', $normalizedTimeRule) || array_key_exists('endTime', $normalizedTimeRule)) {
            $messages->addWarning($timeRulePath, 'les clés « startTime » et « endTime » sont ignorées à côté de « timeSlots ».');
        }
        unset($normalizedTimeRule['startTime'], $normalizedTimeRule['endTime']);

        return $normalizedTimeRule;
    }

    /**
     * Each slot is checked alone, then the slots together when each one is valid, so a bad slot is reported once.
     *
     * @param list<mixed> $timeSlots
     *
     * @return list<mixed>
     */
    private function validateEveryTimeSlot(array $timeSlots, string $timeSlotsPath, PivotMessages $messages): array
    {
        if ([] === $timeSlots) {
            $this->valueChecker->reportViolations($timeSlots, new TimeSlotsRequirements(), $timeSlotsPath, $messages);

            return [];
        }

        $normalizedTimeSlots = [];
        $everyTimeSlotIsValid = true;
        foreach ($timeSlots as $timeSlotIndex => $timeSlot) {
            $timeSlotPath = sprintf('%s[%d]', $timeSlotsPath, $timeSlotIndex);

            $normalizedTimeSlot = $this->singleTimeSlotReader->normalizeTimeSlot($timeSlot, $timeSlotPath, $messages);

            $timeSlotIsValid = $this->valueChecker->reportViolations([$normalizedTimeSlot], new TimeSlotsRequirements(), $timeSlotPath, $messages);
            $everyTimeSlotIsValid = $everyTimeSlotIsValid && $timeSlotIsValid;
            $normalizedTimeSlots[] = $normalizedTimeSlot;
        }

        if ($everyTimeSlotIsValid) {
            $this->valueChecker->reportViolations($normalizedTimeSlots, new TimeSlotsRequirements(), $timeSlotsPath, $messages);
        }

        return $normalizedTimeSlots;
    }

    /**
     * Each slot is checked with the slots kept before it, so a slot that overlaps them is dropped and the others stay.
     *
     * @param list<mixed> $timeSlots
     *
     * @return list<mixed>|null null when no slot is kept
     */
    private function keepTimeSlotsThatFitTogether(array $timeSlots, string $timeSlotsPath, PivotMessages $messages): ?array
    {
        $keptTimeSlots = [];
        foreach ($timeSlots as $timeSlotIndex => $timeSlot) {
            $timeSlotPath = sprintf('%s[%d]', $timeSlotsPath, $timeSlotIndex);

            $normalizedTimeSlot = $this->singleTimeSlotReader->normalizeTimeSlot($timeSlot, $timeSlotPath, $messages);

            $violationMessages = $this->valueChecker->listViolationMessages([...$keptTimeSlots, $normalizedTimeSlot], new TimeSlotsRequirements());
            if ([] !== $violationMessages) {
                $messages->addViolations(PivotReadingMode::Tolerant, $timeSlotPath, $violationMessages, self::TIME_SLOT_IGNORED_MESSAGE);

                continue;
            }

            $keptTimeSlots[] = $normalizedTimeSlot;
        }

        if ([] === $keptTimeSlots) {
            $messages->addViolations(PivotReadingMode::Tolerant, $timeSlotsPath, [new TimeSlotsRequirements()->noTimeSlotMessage], self::TIME_RULE_IGNORED_MESSAGE);

            return null;
        }

        return $keptTimeSlots;
    }
}
