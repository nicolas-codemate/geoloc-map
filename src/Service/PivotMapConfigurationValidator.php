<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotReadingMode;
use App\Enum\TimeRuleMode;
use App\Model\MapConfig;
use App\Model\PivotMessages;
use App\Model\PivotNameRegistry;
use App\Model\PivotTolerantReadingResult;
use App\Model\PivotValidationResult;
use App\Model\TimeRule;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultLatitudeRequirements;
use App\Validator\DefaultLongitudeRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\ExistingTimeRuleDays;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\RefreshIntervalRequirements;
use App\Validator\TimeRuleDaysRequirements;
use App\Validator\TimeSlotsRequirements;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Applies the rules of the administration forms to a decoded GEOLOC_OBJECTS value: any error refuses every map,
 * warnings report the defaults applied and the keys ignored. Messages never print a URL nor a query parameter value.
 *
 * The tolerant reading applies the same rules to one map: an invalid value gets its default, an invalid day, slot,
 * rule or object is dropped, and each of them is a warning.
 */
final readonly class PivotMapConfigurationValidator
{
    private const string ROOT_PATH = 'fichier';

    private const array MAP_KEYS = [
        'mapName',
        'default_latitude',
        'default_longitude',
        'default_zoom_level',
        'refresh_interval',
        'last_known_position_max_age',
        'custom_message',
        'time_ranges',
        'objects',
    ];

    private const array TIME_RULE_KEYS = ['days', 'startTime', 'endTime', 'timeSlots'];

    private const array LEGACY_TIME_RULE_KEYS = ['start', 'end'];

    private const array TIME_SLOT_KEYS = ['startTime', 'endTime'];

    private const array MAP_DEFAULT_VALUES = [
        'default_latitude' => [MapConfig::DEFAULT_COORDINATE, ''],
        'default_longitude' => [MapConfig::DEFAULT_COORDINATE, ''],
        'default_zoom_level' => [MapConfig::DEFAULT_ZOOM_LEVEL, ''],
        'refresh_interval' => [MapConfig::DEFAULT_REFRESH_INTERVAL, ' ms'],
        'last_known_position_max_age' => [MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE, ' s'],
    ];

    private const string TIME_RULES_NOT_A_LIST_MESSAGE = 'les règles horaires doivent être une liste.';

    private const string TIME_RULE_NOT_AN_OBJECT_MESSAGE = 'la règle horaire doit être un objet JSON.';

    private const string TIME_SLOTS_NOT_A_LIST_MESSAGE = 'les créneaux doivent être une liste.';

    private const string DEFAULT_VALUE_APPLIED_MESSAGE = 'La valeur par défaut %s%s est appliquée.';

    private const string DEFAULT_CUSTOM_MESSAGE_APPLIED_MESSAGE = 'Le message par défaut est appliqué.';

    private const string DAY_IGNORED_MESSAGE = 'Le jour est ignoré.';

    private const string TIME_SLOT_IGNORED_MESSAGE = 'Le créneau est ignoré.';

    private const string TIME_RULE_IGNORED_MESSAGE = 'La règle est ignorée.';

    private const string TIME_RULE_APPLIED_AS_CLOSED_MESSAGE = 'La règle est appliquée comme une règle « closed ».';

    private const string ONE_MINUTE_TIME_RULE_APPLIED_AS_CLOSED_MESSAGE = "Une règle qui n'ouvre qu'une minute est appliquée comme une règle « closed ».";

    private const string TIME_SLOT_APPLIED_MESSAGE = 'Le créneau appliqué est de %s à %s.';

    private const string TIME_RULES_IGNORED_MESSAGE = 'Les règles horaires sont ignorées.';

    private PivotValueChecker $valueChecker;

    private PivotObjectsValidator $objectsValidator;

    public function __construct(ValidatorInterface $validator)
    {
        $this->valueChecker = new PivotValueChecker($validator);
        $this->objectsValidator = new PivotObjectsValidator($this->valueChecker);
    }

    public function validate(mixed $decodedMapConfigurations): PivotValidationResult
    {
        if (!is_array($decodedMapConfigurations) || !array_is_list($decodedMapConfigurations)) {
            return new PivotValidationResult([], [self::formatFileMessage('La racine du fichier doit être un tableau de cartes.')], []);
        }

        if ([] === $decodedMapConfigurations) {
            return new PivotValidationResult([], [self::formatFileMessage('Le fichier ne contient aucune carte.')], []);
        }

        $normalizedMapConfigurations = [];
        $messages = new PivotMessages();
        $mapNameRegistry = new PivotNameRegistry();

        foreach ($decodedMapConfigurations as $mapIndex => $mapConfiguration) {
            $mapRank = $mapIndex + 1;
            $mapPositionInFile = sprintf('%s carte du fichier', self::formatOrdinal($mapRank));
            $normalizedMapConfiguration = $this->validateMap(
                $mapConfiguration,
                $this->describeMapInFile($mapConfiguration, $mapRank, $mapPositionInFile),
                $mapPositionInFile,
                $mapNameRegistry,
                $messages,
            );
            if (null !== $normalizedMapConfiguration) {
                $normalizedMapConfigurations[] = $normalizedMapConfiguration;
            }
        }

        if ($messages->hasErrors()) {
            return new PivotValidationResult([], $messages->getErrors(), $messages->getWarnings());
        }

        return new PivotValidationResult($normalizedMapConfigurations, [], $messages->getWarnings());
    }

    public static function describeMapByName(string $mapName): string
    {
        return sprintf("Carte «\u{202F}%s\u{202F}»", $mapName);
    }

    private function describeMapInFile(mixed $mapConfiguration, int $mapRank, string $mapPositionInFile): string
    {
        $mapName = PivotValueChecker::isJsonObject($mapConfiguration) ? ($mapConfiguration['mapName'] ?? null) : null;
        $mapNameIsUsable = is_string($mapName) && [] === $this->valueChecker->listViolationMessages($mapName, new MapNameRequirements());

        if ($mapNameIsUsable) {
            return sprintf('%s (%s du fichier)', self::describeMapByName($mapName), self::formatOrdinal($mapRank));
        }

        return $mapPositionInFile;
    }

    private static function formatOrdinal(int $rank): string
    {
        return 1 === $rank ? '1re' : $rank . 'e';
    }

    private static function mapKeyPath(string $mapLabel, string $mapKey): string
    {
        return sprintf('%s, %s', $mapLabel, $mapKey);
    }

    /**
     * Reads one map the way the import does, but never refuses it: the map was found by its name, so the name is not checked.
     *
     * @param array<mixed> $mapConfiguration
     */
    public function readMapTolerantly(array $mapConfiguration, string $mapName): PivotTolerantReadingResult
    {
        $mapLabel = self::describeMapByName($mapName);
        $messages = new PivotMessages();

        $this->valueChecker->warnAboutUnknownKeys($mapConfiguration, self::MAP_KEYS, $mapLabel, $messages);
        $knownValues = PivotValueChecker::keepKnownKeysWithAValue($mapConfiguration, self::MAP_KEYS);

        $normalizedValue = [
            'mapName' => $mapName,
            'default_latitude' => $this->readNumberOrDefault($knownValues, 'default_latitude', new DefaultLatitudeRequirements(), $mapLabel, $messages),
            'default_longitude' => $this->readNumberOrDefault($knownValues, 'default_longitude', new DefaultLongitudeRequirements(), $mapLabel, $messages),
            'default_zoom_level' => $this->readNumberOrDefault($knownValues, 'default_zoom_level', new DefaultZoomLevelRequirements(), $mapLabel, $messages),
            'refresh_interval' => $this->readWholeNumberOrDefault(
                $knownValues,
                'refresh_interval',
                new RefreshIntervalRequirements(),
                RefreshIntervalRequirements::MINIMUM_IN_MILLISECONDS,
                RefreshIntervalRequirements::MAXIMUM_IN_MILLISECONDS,
                $mapLabel,
                $messages,
            ),
            'last_known_position_max_age' => $this->readWholeNumberOrDefault(
                $knownValues,
                'last_known_position_max_age',
                new LastKnownPositionMaxAgeRequirements(),
                LastKnownPositionMaxAgeRequirements::MINIMUM_IN_SECONDS,
                LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS,
                $mapLabel,
                $messages,
            ),
        ];

        if (array_key_exists('custom_message', $knownValues)) {
            $customMessageViolations = $this->valueChecker->listViolationMessages($knownValues['custom_message'], new CustomMessageRequirements());
            if ([] === $customMessageViolations) {
                $normalizedValue['custom_message'] = $knownValues['custom_message'];
            } else {
                $messages->addWarning(
                    self::mapKeyPath($mapLabel, 'custom_message'),
                    implode(' ', $customMessageViolations) . ' ' . self::DEFAULT_CUSTOM_MESSAGE_APPLIED_MESSAGE,
                );
            }
        }

        if (array_key_exists('time_ranges', $knownValues)) {
            $normalizedValue['time_ranges'] = $this->readTimeRulesAtPath($knownValues['time_ranges'], self::mapKeyPath($mapLabel, 'time_ranges'), $messages);
        }

        $normalizedValue['objects'] = $this->objectsValidator->readObjects(
            $knownValues['objects'] ?? [],
            self::mapKeyPath($mapLabel, 'objects'),
            $messages,
            PivotReadingMode::Tolerant,
        );

        return new PivotTolerantReadingResult($normalizedValue, $messages->getWarnings());
    }

    /**
     * @param mixed $timeRules the "time_ranges" value of one map in pivot format
     *
     * @return PivotTolerantReadingResult its normalized value is keyed by the index of the rule, a dropped rule leaves a hole
     */
    public function readTimeRulesTolerantly(mixed $timeRules, string $mapName): PivotTolerantReadingResult
    {
        $messages = new PivotMessages();
        $normalizedTimeRules = $this->readTimeRulesAtPath($timeRules, self::mapKeyPath(self::describeMapByName($mapName), 'time_ranges'), $messages);

        return new PivotTolerantReadingResult($normalizedTimeRules, $messages->getWarnings());
    }

    /**
     * @param array<string, mixed> $knownValues
     */
    private function readNumberOrDefault(array $knownValues, string $mapKey, Constraint $constraint, string $mapLabel, PivotMessages $messages): int|float
    {
        [$defaultValue, $defaultValueUnit] = self::MAP_DEFAULT_VALUES[$mapKey];
        if (!array_key_exists($mapKey, $knownValues)) {
            return $defaultValue;
        }

        $violationMessages = $this->valueChecker->listViolationMessages($knownValues[$mapKey], $constraint);
        if ([] === $violationMessages) {
            return $knownValues[$mapKey];
        }

        $messages->addWarning(
            self::mapKeyPath($mapLabel, $mapKey),
            implode(' ', $violationMessages) . ' ' . sprintf(self::DEFAULT_VALUE_APPLIED_MESSAGE, $defaultValue, $defaultValueUnit),
        );

        return $defaultValue;
    }

    /**
     * A whole number inside the range of the constraint but not a multiple of its unit is kept: json mode has always served it.
     *
     * @param array<string, mixed> $knownValues
     */
    private function readWholeNumberOrDefault(
        array $knownValues,
        string $mapKey,
        Constraint $constraint,
        int $minimum,
        int $maximum,
        string $mapLabel,
        PivotMessages $messages,
    ): int {
        [$defaultValue, $defaultValueUnit] = self::MAP_DEFAULT_VALUES[$mapKey];
        $defaultWholeNumber = (int) $defaultValue;
        if (!array_key_exists($mapKey, $knownValues)) {
            return $defaultWholeNumber;
        }

        $value = $knownValues[$mapKey];
        $violationMessages = $this->valueChecker->listViolationMessages($value, $constraint);
        if ([] === $violationMessages) {
            return $value;
        }

        $explanation = implode(' ', $violationMessages) . self::describeValueRead($value, $defaultValueUnit);
        if (is_int($value) && $value >= $minimum && $value <= $maximum) {
            $messages->addWarning(self::mapKeyPath($mapLabel, $mapKey), $explanation . ' ' . PivotMessages::VALUE_KEPT_IN_JSON_MODE_MESSAGE);

            return $value;
        }

        $messages->addWarning(
            self::mapKeyPath($mapLabel, $mapKey),
            $explanation . ' ' . sprintf(self::DEFAULT_VALUE_APPLIED_MESSAGE, $defaultValue, $defaultValueUnit),
        );

        return $defaultWholeNumber;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readTimeRulesAtPath(mixed $timeRules, string $timeRulesPath, PivotMessages $messages): array
    {
        if (null === $timeRules) {
            return [];
        }

        if (!is_array($timeRules) || !array_is_list($timeRules)) {
            $messages->addWarning($timeRulesPath, self::TIME_RULES_NOT_A_LIST_MESSAGE . ' ' . self::TIME_RULES_IGNORED_MESSAGE);

            return [];
        }

        $normalizedTimeRules = [];
        foreach ($timeRules as $timeRuleIndex => $timeRule) {
            $normalizedTimeRule = $this->readTimeRuleTolerantly($timeRule, sprintf('%s[%d]', $timeRulesPath, $timeRuleIndex), $messages);
            if (null !== $normalizedTimeRule) {
                $normalizedTimeRules[$timeRuleIndex] = $normalizedTimeRule;
            }
        }

        return $normalizedTimeRules;
    }

    /**
     * @return array<string, mixed>|null null when the rule is dropped
     */
    private function readTimeRuleTolerantly(mixed $timeRule, string $timeRulePath, PivotMessages $messages): ?array
    {
        if (!PivotValueChecker::isJsonObject($timeRule)) {
            $messages->addWarning($timeRulePath, self::TIME_RULE_NOT_AN_OBJECT_MESSAGE . ' ' . self::TIME_RULE_IGNORED_MESSAGE);

            return null;
        }

        $normalizedTimeRule = $this->warnAboutLegacyAndUnknownTimeRuleKeys($timeRule, $timeRulePath, $messages);

        $keptDays = $this->keepValidDays($normalizedTimeRule['days'] ?? null, $timeRulePath . '.days', $messages);
        if (null === $keptDays) {
            return null;
        }
        $normalizedTimeRule['days'] = $keptDays;

        if (array_key_exists('timeSlots', $timeRule)) {
            return $this->readTimeRuleWithTimeSlotsTolerantly($timeRule['timeSlots'], $normalizedTimeRule, $timeRulePath, $messages);
        }

        return $this->readTimeRuleWithSingleSlotTolerantly($normalizedTimeRule, $timeRulePath, $messages);
    }

    /**
     * @return list<string>|null null when no day is left
     */
    private function keepValidDays(mixed $days, string $daysPath, PivotMessages $messages): ?array
    {
        if (!is_array($days) || !array_is_list($days)) {
            $this->warnThatTheRuleHasNoUsableDays($days, $daysPath, $messages);

            return null;
        }

        $keptDays = [];
        foreach ($days as $dayIndex => $day) {
            $violationMessages = $this->valueChecker->listViolationMessages([$day], new ExistingTimeRuleDays());
            if ([] === $violationMessages) {
                $keptDays[] = $day;

                continue;
            }

            $messages->addWarning(
                sprintf('%s[%d]', $daysPath, $dayIndex),
                implode(' ', $violationMessages) . ' ' . self::DAY_IGNORED_MESSAGE,
            );
        }

        if ([] === $keptDays) {
            $this->warnThatTheRuleHasNoUsableDays([], $daysPath, $messages);

            return null;
        }

        return $keptDays;
    }

    private function warnThatTheRuleHasNoUsableDays(mixed $days, string $daysPath, PivotMessages $messages): void
    {
        $dayMessages = new PivotMessages();
        $this->validateDays($days, $daysPath, $dayMessages);

        $messages->appendErrorsAsWarnings($dayMessages, self::TIME_RULE_IGNORED_MESSAGE);
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>|null null when the rule is dropped
     */
    private function readTimeRuleWithTimeSlotsTolerantly(mixed $timeSlots, array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): ?array
    {
        $normalizedTimeRule = self::dropBoundsNextToTimeSlots($normalizedTimeRule, $timeRulePath, $messages);
        $timeSlotsPath = $timeRulePath . '.timeSlots';

        if (!is_array($timeSlots) || !array_is_list($timeSlots)) {
            $messages->addWarning($timeSlotsPath, self::TIME_SLOTS_NOT_A_LIST_MESSAGE . ' ' . self::TIME_RULE_IGNORED_MESSAGE);

            return null;
        }

        $keptTimeSlots = [];
        foreach ($timeSlots as $timeSlotIndex => $timeSlot) {
            $timeSlotPath = sprintf('%s[%d]', $timeSlotsPath, $timeSlotIndex);

            $normalizedTimeSlot = $this->normalizeTimeSlot($timeSlot, $timeSlotPath, $messages);

            $violationMessages = $this->valueChecker->listViolationMessages([...$keptTimeSlots, $normalizedTimeSlot], new TimeSlotsRequirements());
            if ([] !== $violationMessages) {
                $messages->addWarning($timeSlotPath, implode(' ', $violationMessages) . ' ' . self::TIME_SLOT_IGNORED_MESSAGE);

                continue;
            }

            $keptTimeSlots[] = $normalizedTimeSlot;
        }

        if ([] === $keptTimeSlots) {
            $messages->addWarning($timeSlotsPath, new TimeSlotsRequirements()->noTimeSlotMessage . ' ' . self::TIME_RULE_IGNORED_MESSAGE);

            return null;
        }

        $normalizedTimeRule['timeSlots'] = $keptTimeSlots;

        return $normalizedTimeRule;
    }

    /**
     * An absent bound is the default one without a warning: json mode has always read it that way.
     *
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>|null null when the rule is dropped
     */
    private function readTimeRuleWithSingleSlotTolerantly(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): ?array
    {
        $startTime = $normalizedTimeRule['startTime'] ?? null;
        if (is_string($startTime) && TimeRuleMode::TimeSlots !== TimeRuleMode::fromPivotStartTime($startTime)) {
            return self::dropEndTimeOfKeywordRule($normalizedTimeRule, $startTime, $timeRulePath, $messages);
        }

        $boundMessages = new PivotMessages();
        if (!self::reportBoundsThatAreNotStrings($normalizedTimeRule, $timeRulePath, $boundMessages)) {
            $messages->appendErrorsAsWarnings($boundMessages, self::TIME_RULE_IGNORED_MESSAGE);

            return null;
        }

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
            $messages->addWarning($timeRulePath, $explanation . ' ' . $closedRuleMessage);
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

    /**
     * @return array<string, mixed>|null
     */
    private function validateMap(mixed $mapConfiguration, string $mapLabel, string $mapPositionInFile, PivotNameRegistry $mapNameRegistry, PivotMessages $messages): ?array
    {
        if (!PivotValueChecker::isJsonObject($mapConfiguration)) {
            $messages->addError($mapLabel, 'la carte doit être un objet JSON.');

            return null;
        }

        $this->valueChecker->warnAboutUnknownKeys($mapConfiguration, self::MAP_KEYS, $mapLabel, $messages);
        $normalizedMapConfiguration = PivotValueChecker::keepKnownKeysWithAValue($mapConfiguration, self::MAP_KEYS);

        foreach (self::MAP_DEFAULT_VALUES as $mapKey => [$defaultValue, $defaultValueUnit]) {
            if (array_key_exists($mapKey, $normalizedMapConfiguration)) {
                continue;
            }

            $normalizedMapConfiguration[$mapKey] = $defaultValue;
            $messages->addWarning(
                self::mapKeyPath($mapLabel, $mapKey),
                sprintf('valeur absente, la valeur par défaut %s%s est appliquée.', $defaultValue, $defaultValueUnit),
            );
        }

        if (!array_key_exists('objects', $normalizedMapConfiguration)) {
            $normalizedMapConfiguration['objects'] = [];
            $messages->addWarning(self::mapKeyPath($mapLabel, 'objects'), 'valeur absente, la carte est importée sans objet.');
        }

        $mapName = $normalizedMapConfiguration['mapName'] ?? null;
        $mapNameIsValid = $this->valueChecker->reportViolations($mapName, new MapNameRequirements(), self::mapKeyPath($mapLabel, 'mapName'), $messages);
        if ($mapNameIsValid && is_string($mapName)) {
            $mapNameRegistry->reportDuplicate($mapName, self::mapKeyPath($mapLabel, 'mapName'), 'la ' . $mapPositionInFile, $messages);
        }

        $this->valueChecker->reportViolations($normalizedMapConfiguration['default_latitude'], new DefaultLatitudeRequirements(), self::mapKeyPath($mapLabel, 'default_latitude'), $messages);
        $this->valueChecker->reportViolations($normalizedMapConfiguration['default_longitude'], new DefaultLongitudeRequirements(), self::mapKeyPath($mapLabel, 'default_longitude'), $messages);
        $this->valueChecker->reportViolations($normalizedMapConfiguration['default_zoom_level'], new DefaultZoomLevelRequirements(), self::mapKeyPath($mapLabel, 'default_zoom_level'), $messages);
        $this->reportViolationsWithValueRead(
            $normalizedMapConfiguration['refresh_interval'],
            new RefreshIntervalRequirements(),
            self::MAP_DEFAULT_VALUES['refresh_interval'][1],
            self::mapKeyPath($mapLabel, 'refresh_interval'),
            $messages,
        );
        $this->reportViolationsWithValueRead(
            $normalizedMapConfiguration['last_known_position_max_age'],
            new LastKnownPositionMaxAgeRequirements(),
            self::MAP_DEFAULT_VALUES['last_known_position_max_age'][1],
            self::mapKeyPath($mapLabel, 'last_known_position_max_age'),
            $messages,
        );

        if (array_key_exists('custom_message', $normalizedMapConfiguration)) {
            $this->valueChecker->reportViolations($normalizedMapConfiguration['custom_message'], new CustomMessageRequirements(), self::mapKeyPath($mapLabel, 'custom_message'), $messages);
        }

        if (array_key_exists('time_ranges', $normalizedMapConfiguration)) {
            $normalizedMapConfiguration['time_ranges'] = $this->validateTimeRules(
                $normalizedMapConfiguration['time_ranges'],
                self::mapKeyPath($mapLabel, 'time_ranges'),
                $messages,
            );
        }

        $normalizedMapConfiguration['objects'] = $this->objectsValidator->readObjects(
            $normalizedMapConfiguration['objects'],
            self::mapKeyPath($mapLabel, 'objects'),
            $messages,
            PivotReadingMode::Strict,
        );

        return $normalizedMapConfiguration;
    }

    /**
     * The constraint speaks in the unit of the form, while the file holds a smaller unit: the message adds the value read.
     */
    private function reportViolationsWithValueRead(mixed $value, Constraint $constraint, string $unit, string $path, PivotMessages $messages): void
    {
        $valueReadSuffix = self::describeValueRead($value, $unit);

        foreach ($this->valueChecker->listViolationMessages($value, $constraint) as $violationMessage) {
            $messages->addError($path, $violationMessage . $valueReadSuffix);
        }
    }

    private static function describeValueRead(mixed $value, string $unit): string
    {
        return is_int($value) ? sprintf(' (valeur lue : %d%s)', $value, $unit) : '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function validateTimeRules(mixed $timeRules, string $timeRulesPath, PivotMessages $messages): array
    {
        if (!is_array($timeRules) || !array_is_list($timeRules)) {
            $messages->addError($timeRulesPath, self::TIME_RULES_NOT_A_LIST_MESSAGE);

            return [];
        }

        $normalizedTimeRules = [];
        foreach ($timeRules as $timeRuleIndex => $timeRule) {
            $normalizedTimeRules[] = $this->validateTimeRule($timeRule, sprintf('%s[%d]', $timeRulesPath, $timeRuleIndex), $messages);
        }

        return $normalizedTimeRules;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTimeRule(mixed $timeRule, string $timeRulePath, PivotMessages $messages): array
    {
        if (!PivotValueChecker::isJsonObject($timeRule)) {
            $messages->addError($timeRulePath, self::TIME_RULE_NOT_AN_OBJECT_MESSAGE);

            return [];
        }

        $normalizedTimeRule = $this->warnAboutLegacyAndUnknownTimeRuleKeys($timeRule, $timeRulePath, $messages);

        $this->validateDays($normalizedTimeRule['days'] ?? [], $timeRulePath . '.days', $messages);

        if (array_key_exists('timeSlots', $timeRule)) {
            return $this->normalizeTimeRuleWithTimeSlots($timeRule['timeSlots'], $normalizedTimeRule, $timeRulePath, $messages);
        }

        return $this->normalizeTimeRuleWithSingleSlot($normalizedTimeRule, $timeRulePath, $messages);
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

    private function validateDays(mixed $days, string $daysPath, PivotMessages $messages): void
    {
        if (!is_array($days) || !array_is_list($days)) {
            $messages->addError($daysPath, TimeRuleDaysRequirements::NOT_A_LIST_MESSAGE);

            return;
        }

        if ([] === $days) {
            $this->valueChecker->reportViolations($days, new TimeRuleDaysRequirements(), $daysPath, $messages);

            return;
        }

        foreach ($days as $dayIndex => $day) {
            $this->valueChecker->reportViolations([$day], new ExistingTimeRuleDays(), sprintf('%s[%d]', $daysPath, $dayIndex), $messages);
        }
    }

    /**
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>
     */
    private function normalizeTimeRuleWithTimeSlots(
        mixed $timeSlots,
        array $normalizedTimeRule,
        string $timeRulePath,
        PivotMessages $messages,
    ): array {
        $normalizedTimeRule = self::dropBoundsNextToTimeSlots($normalizedTimeRule, $timeRulePath, $messages);

        $normalizedTimeRule['timeSlots'] = $this->validateTimeSlots($timeSlots, $timeRulePath . '.timeSlots', $messages);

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
     * @return list<mixed>
     */
    private function validateTimeSlots(mixed $timeSlots, string $timeSlotsPath, PivotMessages $messages): array
    {
        if (!is_array($timeSlots) || !array_is_list($timeSlots)) {
            $messages->addError($timeSlotsPath, self::TIME_SLOTS_NOT_A_LIST_MESSAGE);

            return [];
        }

        if ([] === $timeSlots) {
            $this->valueChecker->reportViolations($timeSlots, new TimeSlotsRequirements(), $timeSlotsPath, $messages);

            return [];
        }

        $normalizedTimeSlots = [];
        $everyTimeSlotIsValid = true;
        foreach ($timeSlots as $timeSlotIndex => $timeSlot) {
            $timeSlotPath = sprintf('%s[%d]', $timeSlotsPath, $timeSlotIndex);

            $normalizedTimeSlot = $this->normalizeTimeSlot($timeSlot, $timeSlotPath, $messages);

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
     * @param array<string, mixed> $normalizedTimeRule
     *
     * @return array<string, mixed>
     */
    private function normalizeTimeRuleWithSingleSlot(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): array
    {
        $startTime = $normalizedTimeRule['startTime'] ?? null;

        if (is_string($startTime) && TimeRuleMode::TimeSlots !== TimeRuleMode::fromPivotStartTime($startTime)) {
            return self::dropEndTimeOfKeywordRule($normalizedTimeRule, $startTime, $timeRulePath, $messages);
        }

        if (!self::reportBoundsThatAreNotStrings($normalizedTimeRule, $timeRulePath, $messages)) {
            return $normalizedTimeRule;
        }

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
    private static function reportBoundsThatAreNotStrings(array $normalizedTimeRule, string $timeRulePath, PivotMessages $messages): bool
    {
        $bothBoundsAreStrings = true;
        foreach (self::TIME_SLOT_KEYS as $boundKey) {
            $bound = $normalizedTimeRule[$boundKey] ?? null;
            if (null !== $bound && !is_string($bound)) {
                $messages->addError($timeRulePath . '.' . $boundKey, "l'heure doit être une chaîne de caractères au format HH:MM.");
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

    private function normalizeTimeSlot(mixed $timeSlot, string $timeSlotPath, PivotMessages $messages): mixed
    {
        if (!PivotValueChecker::isJsonObject($timeSlot)) {
            return $timeSlot;
        }

        $this->valueChecker->warnAboutUnknownKeys($timeSlot, self::TIME_SLOT_KEYS, $timeSlotPath, $messages);

        return PivotValueChecker::keepKnownKeysWithAValue($timeSlot, self::TIME_SLOT_KEYS);
    }

    public static function formatFileMessage(string $message): string
    {
        return PivotMessages::formatMessage(self::ROOT_PATH, $message);
    }
}
