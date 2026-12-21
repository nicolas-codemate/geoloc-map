<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotReadingMode;
use App\Enum\TimeRuleMode;
use App\Model\PivotMessages;
use App\Model\TimeRule;
use App\Validator\TimeSlotsRequirements;

/**
 * Reads one time slot of a rule in GEOLOC_OBJECTS: an entry of "timeSlots", or the "startTime" and "endTime" of the rule.
 */
final readonly class PivotSingleTimeSlotReader
{
    private const array TIME_SLOT_KEYS = ['startTime', 'endTime'];

    private const string TIME_RULE_APPLIED_AS_CLOSED_MESSAGE = 'La règle est appliquée comme une règle « closed ».';

    private const string ONE_MINUTE_TIME_RULE_APPLIED_AS_CLOSED_MESSAGE = "Une règle qui n'ouvre qu'une minute est appliquée comme une règle « closed ».";

    private const string TIME_SLOT_APPLIED_MESSAGE = 'Le créneau appliqué est de %s à %s : écrivez ces heures au format HH:MM pour le garder.';

    private const string CORRECTION_MESSAGE = 'Corrigez la règle : %s.';

    private const array TIME_RULE_KEYWORDS = [TimeRule::OPEN_KEYWORD, TimeRule::CLOSED_KEYWORD];

    public function __construct(
        private PivotValueChecker $valueChecker,
    ) {
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>|null null when the tolerant reading drops the rule
     */
    public function readTimeRuleWithSingleSlot(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages, PivotReadingMode $readingMode): ?array
    {
        $startTime = $normalizedTimeRule['startTime'] ?? null;
        if (is_string($startTime) && TimeRuleMode::TimeSlots !== TimeRuleMode::fromPivotStartTime($startTime)) {
            return self::dropEndTimeOfKeywordRule($normalizedTimeRule, $startTime, $timeRulePath, $messages);
        }

        if (!self::reportBoundsThatAreNotStrings($normalizedTimeRule, $timeRulePath, $messages, $readingMode)) {
            return match ($readingMode) {
                PivotReadingMode::Strict, PivotReadingMode::StrictKeepingJsonModeValues => $normalizedTimeRule,
                PivotReadingMode::Tolerant => null,
            };
        }

        return match ($readingMode) {
            PivotReadingMode::Strict, PivotReadingMode::StrictKeepingJsonModeValues => $this->validateSingleSlot($normalizedTimeRule, $timeRulePath, $messages),
            PivotReadingMode::Tolerant => $this->keepSingleSlotOrReplaceItsBounds($normalizedTimeRule, $timeRulePath, $messages),
        };
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>
     */
    private static function dropEndTimeOfKeywordRule(array $normalizedTimeRule, string $keyword, string $timeRulePath, PivotMessages $messages): array
    {
        if (array_key_exists('endTime', $normalizedTimeRule)) {
            $messages->addWarning(
                $timeRulePath . '.endTime',
                sprintf('la clé « endTime » est ignorée pour une règle « %s ».', $keyword),
            );
            unset($normalizedTimeRule['endTime']);
        }

        return $normalizedTimeRule;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     */
    private static function reportBoundsThatAreNotStrings(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages, PivotReadingMode $readingMode): bool
    {
        $bothBoundsAreStrings = true;
        foreach (self::TIME_SLOT_KEYS as $boundKey) {
            $bound = $normalizedTimeRule[$boundKey] ?? null;
            if (null !== $bound && !is_string($bound)) {
                $messages->addErrorOrWarning(
                    $readingMode,
                    $timeRulePath . '.' . $boundKey,
                    "l'heure doit être une chaîne de caractères au format HH:MM.",
                    PivotTimeRulesValidator::TIME_RULE_IGNORED_MESSAGE,
                );
                $bothBoundsAreStrings = false;
            }
        }

        return $bothBoundsAreStrings;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>
     */
    private function validateSingleSlot(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): array
    {
        $normalizedTimeRule = $this->applyDefaultBounds($normalizedTimeRule, $timeRulePath, $messages);

        $singleTimeSlot = ['startTime' => $normalizedTimeRule['startTime'], 'endTime' => $normalizedTimeRule['endTime']];
        $this->valueChecker->reportViolations([$singleTimeSlot], new TimeSlotsRequirements(), $timeRulePath, $messages);

        return $normalizedTimeRule;
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>
     */
    private function applyDefaultBounds(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): array
    {
        $startTimeIsMissing = !array_key_exists('startTime', $normalizedTimeRule);
        $endTimeIsMissing = !array_key_exists('endTime', $normalizedTimeRule);

        if ($startTimeIsMissing && $endTimeIsMissing) {
            $messages->addWarning(
                $timeRulePath,
                sprintf('aucun créneau, le créneau par défaut de %s à %s est appliqué.', TimeRule::DEFAULT_START_TIME, TimeRule::DEFAULT_END_TIME),
            );
        } elseif ($startTimeIsMissing) {
            $messages->addWarning(
                $timeRulePath . '.startTime',
                sprintf('valeur absente, la valeur par défaut %s est appliquée.', TimeRule::DEFAULT_START_TIME),
            );
        } elseif ($endTimeIsMissing) {
            $messages->addWarning(
                $timeRulePath . '.endTime',
                sprintf('valeur absente, la valeur par défaut %s est appliquée.', TimeRule::DEFAULT_END_TIME),
            );
        }

        $normalizedTimeRule['startTime'] ??= TimeRule::DEFAULT_START_TIME;
        $normalizedTimeRule['endTime'] ??= TimeRule::DEFAULT_END_TIME;

        return $normalizedTimeRule;
    }

    /**
     * An absent bound is the default one without a warning: json mode has always read it that way.
     *
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>
     */
    private function keepSingleSlotOrReplaceItsBounds(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): array
    {
        $startTime = $normalizedTimeRule['startTime'] ?? TimeRule::DEFAULT_START_TIME;
        $endTime = $normalizedTimeRule['endTime'] ?? TimeRule::DEFAULT_END_TIME;

        $violationMessages = $this->valueChecker->listViolationMessages([['startTime' => $startTime, 'endTime' => $endTime]], new TimeSlotsRequirements());
        if ([] === $violationMessages) {
            return [...$normalizedTimeRule, 'startTime' => $startTime, 'endTime' => $endTime];
        }

        return $this->replaceBoundsThatBreakTheTimeSlotRule($normalizedTimeRule, $startTime, $endTime, $violationMessages, $timeRulePath, $messages);
    }

    /**
     * Bounds such as "24:00", "18h00" or an overnight slot were compared as text with each minute of the day: the rule
     * is replaced by the minutes it opens.
     *
     * @param array<string, mixed> $normalizedTimeRule
     * @param list<string>         $violationMessages
     *
     * @return array<string, mixed>
     */
    private function replaceBoundsThatBreakTheTimeSlotRule(
        array $normalizedTimeRule,
        string $startTime,
        string $endTime,
        array $violationMessages,
        string $timeRulePath,
        PivotMessages $messages,
    ): array {
        $explanation = implode(' ', $violationMessages);
        $openMinutes = self::listMinutesOpenedByLegacyBounds($startTime, $endTime);

        // A slot must end after it starts, so a single open minute cannot be kept: closing the day is closer to it than opening it.
        if (count($openMinutes) <= 1) {
            $closedRuleMessage = [] === $openMinutes ? self::TIME_RULE_APPLIED_AS_CLOSED_MESSAGE : self::ONE_MINUTE_TIME_RULE_APPLIED_AS_CLOSED_MESSAGE;
            $messages->addWarning($timeRulePath, $explanation . ' ' . $closedRuleMessage . self::suggestCorrectedBounds($startTime, $endTime));
            unset($normalizedTimeRule['endTime']);

            return [...$normalizedTimeRule, 'startTime' => TimeRule::CLOSED_KEYWORD];
        }

        $firstOpenMinute = $openMinutes[0];
        $lastOpenMinute = $openMinutes[count($openMinutes) - 1];
        $messages->addWarning(
            $timeRulePath,
            $explanation . ' ' . sprintf(self::TIME_SLOT_APPLIED_MESSAGE, $firstOpenMinute, $lastOpenMinute),
        );

        return [...$normalizedTimeRule, 'startTime' => $firstOpenMinute, 'endTime' => $lastOpenMinute];
    }

    /**
     * A bound such as "8:00" or "Open" closes the rule, which the file did not mean: the correction gives the bound to write.
     */
    private static function suggestCorrectedBounds(string $startTime, string $endTime): string
    {
        $corrections = [];
        $lowercasedStartTime = strtolower($startTime);
        if ($startTime !== $lowercasedStartTime && in_array($lowercasedStartTime, self::TIME_RULE_KEYWORDS, true)) {
            $corrections[] = sprintf('écrivez « %s » en minuscules', $lowercasedStartTime);
        }

        foreach ([$startTime, $endTime] as $bound) {
            if (1 === preg_match('/^\d:[0-5]\d\z/', $bound)) {
                $corrections[] = sprintf('écrivez « 0%s » au lieu de « %s »', $bound, $bound);
            }
        }

        if ([] === $corrections) {
            return '';
        }

        return ' ' . sprintf(self::CORRECTION_MESSAGE, implode(' et ', $corrections));
    }

    /**
     * json mode compared the raw bounds with each minute of the day, and the slot applied keeps the same open minutes.
     *
     * @return list<string> the minutes (H:i) from the start bound to the end bound, both included
     */
    private static function listMinutesOpenedByLegacyBounds(string $startTime, string $endTime): array
    {
        return array_values(array_filter(
            TimeRule::listMinutesOfDay(),
            static fn(string $minute): bool => $minute >= $startTime && $minute <= $endTime,
        ));
    }

    public function normalizeTimeSlot(mixed $timeSlot, string $timeSlotPath, PivotMessages $messages): mixed
    {
        if (!PivotValueChecker::isJsonObject($timeSlot)) {
            return $timeSlot;
        }

        $this->valueChecker->warnAboutUnknownKeys($timeSlot, self::TIME_SLOT_KEYS, $timeSlotPath, $messages);

        return PivotValueChecker::keepKnownKeysWithAValue($timeSlot, self::TIME_SLOT_KEYS);
    }
}
