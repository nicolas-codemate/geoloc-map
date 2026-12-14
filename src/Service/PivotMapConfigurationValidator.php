<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotReadingMode;
use App\Model\MapConfig;
use App\Model\PivotMessages;
use App\Model\PivotNameRegistry;
use App\Model\PivotTolerantReadingResult;
use App\Model\PivotValidationResult;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultLatitudeRequirements;
use App\Validator\DefaultLongitudeRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\RefreshIntervalRequirements;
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

    private const array MAP_DEFAULT_VALUES = [
        'default_latitude' => [MapConfig::DEFAULT_COORDINATE, ''],
        'default_longitude' => [MapConfig::DEFAULT_COORDINATE, ''],
        'default_zoom_level' => [MapConfig::DEFAULT_ZOOM_LEVEL, ''],
        'refresh_interval' => [MapConfig::DEFAULT_REFRESH_INTERVAL, ' ms'],
        'last_known_position_max_age' => [MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE, ' s'],
    ];

    private const string DEFAULT_VALUE_APPLIED_MESSAGE = 'La valeur par défaut %s%s est appliquée.';

    private const string DEFAULT_CUSTOM_MESSAGE_APPLIED_MESSAGE = 'Le message par défaut est appliqué.';

    private PivotValueChecker $valueChecker;

    private PivotTimeRulesValidator $timeRulesValidator;

    private PivotObjectsValidator $objectsValidator;

    public function __construct(ValidatorInterface $validator)
    {
        $this->valueChecker = new PivotValueChecker($validator);
        $this->timeRulesValidator = new PivotTimeRulesValidator($this->valueChecker);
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
            $normalizedValue['time_ranges'] = $this->timeRulesValidator->readTimeRules(
                $knownValues['time_ranges'],
                self::mapKeyPath($mapLabel, 'time_ranges'),
                $messages,
                PivotReadingMode::Tolerant,
            );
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
        $normalizedTimeRules = $this->timeRulesValidator->readTimeRules(
            $timeRules,
            self::mapKeyPath(self::describeMapByName($mapName), 'time_ranges'),
            $messages,
            PivotReadingMode::Tolerant,
        );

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
            $normalizedMapConfiguration['time_ranges'] = $this->timeRulesValidator->readTimeRules(
                $normalizedMapConfiguration['time_ranges'],
                self::mapKeyPath($mapLabel, 'time_ranges'),
                $messages,
                PivotReadingMode::Strict,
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

    public static function formatFileMessage(string $message): string
    {
        return PivotMessages::formatMessage(self::ROOT_PATH, $message);
    }
}
