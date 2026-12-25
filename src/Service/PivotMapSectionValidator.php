<?php

declare(strict_types=1);

namespace App\Service;

use App\Controller\MapController;
use App\Enum\PivotReadingMode;
use App\Model\MapConfig;
use App\Model\PivotMapNameRegistry;
use App\Model\PivotMessages;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultLatitudeRequirements;
use App\Validator\DefaultLongitudeRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\RefreshIntervalRequirements;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Validator\Constraint;

/**
 * Reads one map of GEOLOC_OBJECTS. The tolerant reading applies the default of an invalid value and drops an invalid
 * custom message.
 */
final readonly class PivotMapSectionValidator
{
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

    private const string MAXIMUM_ZOOM_LEVEL_APPLIED_MESSAGE = 'Le niveau de zoom %d est appliqué.';

    private const string ABSENT_VALUE_DEFAULT_APPLIED_MESSAGE = 'valeur absente, la valeur par défaut %s%s est appliquée.';

    private const string DEFAULT_CUSTOM_MESSAGE_APPLIED_MESSAGE = 'Le message par défaut est appliqué.';

    private const string MAP_NOT_AN_OBJECT_MESSAGE = 'la carte doit être un objet JSON.';

    private const string MAP_NOT_SERVED_IN_JSON_MODE_MESSAGE = 'La carte est ignorée : le mode json ne la sert à aucune adresse.';

    private const string MAP_NAME_OUT_OF_THE_ADMINISTRATION_ADDRESSES_MESSAGE = "le nom « %s » ne peut pas figurer dans les adresses de l'administration, qui lisent le texte « %%2F » comme « / ». Le mode json sert la carte, mais l'administration ne pourrait pas l'ouvrir : la carte est ignorée. Renommez-la dans GEOLOC_OBJECTS pour l'importer.";

    private const string MAP_NAME_SEGMENT_ROUTE_NAME = 'map_name_segment';

    private const string EVERY_TIME_RULE_DROPPED_MESSAGE = "Aucune règle horaire n'est gardée : la carte est toujours ouverte, comme en mode json. Corrigez ses règles dans le fichier, ou ajoutez-les ensuite dans l'administration.";

    // A browser turns "/." and "/.." into "/" before it sends the request.
    private const array MAP_NAMES_RESOLVED_BY_BROWSERS = ['.', '..'];

    public function __construct(
        private PivotValueChecker $valueChecker,
        private PivotTimeRulesValidator $timeRulesValidator,
        private PivotObjectsValidator $objectsValidator,
    ) {
    }

    /**
     * The import reads the whole map whatever its name, so one file reports all its errors together. The tolerant reading
     * keeps the maps json mode serves: any other map is dropped, and so is a map whose name differs only by case from an
     * earlier one, since the administration does not tell such names apart.
     *
     * @return array<string, mixed>|null null when the map is not a JSON object, or when the tolerant reading drops it
     */
    public function readMapInFile(mixed $mapConfiguration, int $mapRank, PivotMapNameRegistry $mapNameRegistry, PivotMessages $messages, PivotReadingMode $readingMode): ?array
    {
        $mapPositionInFile = self::describeMapPositionInFile($mapRank);
        if (!PivotValueChecker::isJsonObject($mapConfiguration)) {
            $messages->addErrorOrWarning($readingMode, $mapPositionInFile, self::MAP_NOT_AN_OBJECT_MESSAGE, self::MAP_NOT_SERVED_IN_JSON_MODE_MESSAGE);

            return null;
        }

        $mapName = $mapConfiguration['mapName'] ?? null;
        $mapNameViolationMessages = $this->valueChecker->listViolationMessages($mapName, new MapNameRequirements());
        $mapNameIsValid = [] === $mapNameViolationMessages;
        $mapLabel = $mapNameIsValid && is_string($mapName) ? self::describeMapInFile($mapName, $mapRank) : $mapPositionInFile;
        $mapNamePath = self::mapKeyPath($mapLabel, 'mapName');
        $keptValueContext = $messages->keptValueContext;
        $mapNameIsRefusedButKept = !$mapNameIsValid && null !== $keptValueContext && self::isServedAndOpenedByTheAdministration($mapName);

        $mapNameIsRegistered = false;
        if (is_string($mapName) && ($mapNameIsValid || $mapNameIsRefusedButKept)) {
            $mapNameIsRegistered = $mapNameRegistry->registerOrReportDuplicate($mapName, $mapNamePath, 'la ' . $mapPositionInFile, $messages, $readingMode);
        } else {
            self::reportRefusedMapName($mapName, $mapNameViolationMessages, $mapNamePath, $messages, $readingMode);
        }

        $mapIsDropped = match ($readingMode) {
            // The import goes on to the other values, so one file reports the errors of its names and of its values together.
            PivotReadingMode::Strict => false,
            PivotReadingMode::Tolerant => !$mapNameIsRegistered,
        };
        if ($mapIsDropped) {
            return null;
        }

        if ($mapNameIsRefusedButKept) {
            $messages->addWarningWithConsequence($mapNamePath, $mapNameViolationMessages, $keptValueContext->describeConsequenceOfAKeptMapName($mapName));
        }

        $normalizedMapConfiguration = $this->readMap($mapConfiguration, $mapLabel, $messages, $readingMode);

        return match ($readingMode) {
            PivotReadingMode::Strict => $normalizedMapConfiguration,
            PivotReadingMode::Tolerant => [
                'mapName' => $mapName,
                ...self::listKeptTimeRules($normalizedMapConfiguration, $mapConfiguration, $mapLabel, $messages),
            ],
        };
    }

    /**
     * @param array<mixed> $mapConfiguration
     *
     * @return array<string, mixed>
     */
    public function readMapByName(array $mapConfiguration, string $mapName, PivotMessages $messages): array
    {
        $mapLabel = self::describeMapByName($mapName);

        return ['mapName' => $mapName, ...$this->readMap($mapConfiguration, $mapLabel, $messages, PivotReadingMode::Tolerant)];
    }

    public static function describeMapByName(string $mapName): string
    {
        return sprintf("Carte «\u{202F}%s\u{202F}»", $mapName);
    }

    public static function mapKeyPath(string $mapLabel, string $mapKey): string
    {
        return sprintf('%s, %s', $mapLabel, $mapKey);
    }

    /**
     * @param list<string> $mapNameViolationMessages
     */
    private static function reportRefusedMapName(mixed $mapName, array $mapNameViolationMessages, string $mapNamePath, PivotMessages $messages, PivotReadingMode $readingMode): void
    {
        match ($readingMode) {
            PivotReadingMode::Strict => $messages->addErrors($mapNamePath, $mapNameViolationMessages),
            PivotReadingMode::Tolerant => is_string($mapName) && self::isServedByTheMapRoute($mapName)
                ? $messages->addWarning($mapNamePath, sprintf(self::MAP_NAME_OUT_OF_THE_ADMINISTRATION_ADDRESSES_MESSAGE, $mapName))
                : $messages->addWarningWithConsequence($mapNamePath, $mapNameViolationMessages, self::MAP_NOT_SERVED_IN_JSON_MODE_MESSAGE),
        };
    }

    /**
     * The tolerant reading leaves a hole for each time rule it drops, while a stored map holds a list.
     *
     * @param array<string, mixed> $normalizedMapConfiguration
     * @param array<mixed>         $mapConfiguration the map as written in the file
     *
     * @return array<string, mixed>
     */
    private static function listKeptTimeRules(array $normalizedMapConfiguration, array $mapConfiguration, string $mapLabel, PivotMessages $messages): array
    {
        if (!array_key_exists('time_ranges', $normalizedMapConfiguration)) {
            return $normalizedMapConfiguration;
        }

        $normalizedMapConfiguration['time_ranges'] = array_values($normalizedMapConfiguration['time_ranges']);
        $mapHadTimeRules = [] !== $mapConfiguration['time_ranges'];
        if ($mapHadTimeRules && [] === $normalizedMapConfiguration['time_ranges']) {
            $messages->addWarning(self::mapKeyPath($mapLabel, 'time_ranges'), self::EVERY_TIME_RULE_DROPPED_MESSAGE);
        }

        return $normalizedMapConfiguration;
    }

    /**
     * The import refuses the whole file on any error, so the values it returns for an invalid map are never used.
     *
     * @param array<mixed> $mapConfiguration
     *
     * @return array<string, mixed>
     */
    private function readMap(array $mapConfiguration, string $mapLabel, PivotMessages $messages, PivotReadingMode $readingMode): array
    {
        $this->valueChecker->warnAboutUnknownKeys($mapConfiguration, self::MAP_KEYS, $mapLabel, $messages);
        $knownValues = PivotValueChecker::keepKnownKeysWithAValue($mapConfiguration, self::MAP_KEYS);

        $normalizedMapConfiguration = match ($readingMode) {
            // The import keeps the keys in the order of the file, the tolerant reading builds the map in its own order.
            PivotReadingMode::Strict => $knownValues,
            PivotReadingMode::Tolerant => [],
        };

        $normalizedMapConfiguration['default_latitude'] = $this->readNumber($knownValues, 'default_latitude', new DefaultLatitudeRequirements(), $mapLabel, $messages, $readingMode);
        $normalizedMapConfiguration['default_longitude'] = $this->readNumber($knownValues, 'default_longitude', new DefaultLongitudeRequirements(), $mapLabel, $messages, $readingMode);
        $normalizedMapConfiguration['default_zoom_level'] = $this->readDefaultZoomLevel($knownValues, $mapLabel, $messages, $readingMode);
        $normalizedMapConfiguration['refresh_interval'] = $this->readWholeNumber(
            $knownValues,
            'refresh_interval',
            new RefreshIntervalRequirements(),
            RefreshIntervalRequirements::MINIMUM_IN_MILLISECONDS,
            RefreshIntervalRequirements::MAXIMUM_IN_MILLISECONDS,
            $mapLabel,
            $messages,
            $readingMode,
        );
        $normalizedMapConfiguration['last_known_position_max_age'] = $this->readWholeNumber(
            $knownValues,
            'last_known_position_max_age',
            new LastKnownPositionMaxAgeRequirements(),
            LastKnownPositionMaxAgeRequirements::MINIMUM_IN_SECONDS,
            LastKnownPositionMaxAgeRequirements::MAXIMUM_IN_SECONDS,
            $mapLabel,
            $messages,
            $readingMode,
        );

        if (array_key_exists('custom_message', $knownValues)) {
            $customMessageIsValid = $this->valueChecker->reportViolationsAsErrorsOrWarning(
                $readingMode,
                $knownValues['custom_message'],
                new CustomMessageRequirements(),
                self::mapKeyPath($mapLabel, 'custom_message'),
                $messages,
                self::DEFAULT_CUSTOM_MESSAGE_APPLIED_MESSAGE,
            );
            if ($customMessageIsValid) {
                $normalizedMapConfiguration['custom_message'] = $knownValues['custom_message'];
            }
        }

        if (!array_key_exists('objects', $knownValues)) {
            self::warnAboutAbsentValue($readingMode, self::mapKeyPath($mapLabel, 'objects'), 'valeur absente, la carte est importée sans objet.', $messages);
        }

        if (array_key_exists('time_ranges', $knownValues)) {
            $normalizedMapConfiguration['time_ranges'] = $this->timeRulesValidator->readTimeRules(
                $knownValues['time_ranges'],
                self::mapKeyPath($mapLabel, 'time_ranges'),
                $messages,
                $readingMode,
            );
        }

        $normalizedMapConfiguration['objects'] = $this->objectsValidator->readObjects(
            $knownValues['objects'] ?? [],
            self::mapKeyPath($mapLabel, 'objects'),
            $messages,
            $readingMode,
        );

        return $normalizedMapConfiguration;
    }

    /**
     * @param array<string, mixed> $knownValues
     */
    private function readNumber(array $knownValues, string $mapKey, Constraint $constraint, string $mapLabel, PivotMessages $messages, PivotReadingMode $readingMode): int|float
    {
        [$defaultValue, $defaultValueUnit] = self::MAP_DEFAULT_VALUES[$mapKey];
        $mapKeyPath = self::mapKeyPath($mapLabel, $mapKey);
        if (!array_key_exists($mapKey, $knownValues)) {
            self::warnAboutAbsentValueWithDefault($readingMode, $mapKeyPath, $defaultValue, $defaultValueUnit, $messages);

            return $defaultValue;
        }

        $valueIsValid = $this->valueChecker->reportViolationsAsErrorsOrWarning(
            $readingMode,
            $knownValues[$mapKey],
            $constraint,
            $mapKeyPath,
            $messages,
            sprintf(self::DEFAULT_VALUE_APPLIED_MESSAGE, $defaultValue, $defaultValueUnit),
        );

        return $valueIsValid ? $knownValues[$mapKey] : $defaultValue;
    }

    /**
     * json mode has always shown a zoom level above the maximum at the maximum, the last level the map tiles have.
     *
     * @param array<string, mixed> $knownValues
     */
    private function readDefaultZoomLevel(array $knownValues, string $mapLabel, PivotMessages $messages, PivotReadingMode $readingMode): int|float
    {
        $zoomLevel = $knownValues['default_zoom_level'] ?? null;
        $zoomLevelIsLoweredToTheMaximum = match ($readingMode) {
            PivotReadingMode::Strict => false,
            PivotReadingMode::Tolerant => is_int($zoomLevel) && $zoomLevel > DefaultZoomLevelRequirements::MAXIMUM,
        };
        if (!$zoomLevelIsLoweredToTheMaximum) {
            return $this->readNumber($knownValues, 'default_zoom_level', new DefaultZoomLevelRequirements(), $mapLabel, $messages, $readingMode);
        }

        $messages->addWarningWithConsequence(
            self::mapKeyPath($mapLabel, 'default_zoom_level'),
            $this->valueChecker->listViolationMessages($zoomLevel, new DefaultZoomLevelRequirements()),
            sprintf(self::MAXIMUM_ZOOM_LEVEL_APPLIED_MESSAGE, DefaultZoomLevelRequirements::MAXIMUM),
        );

        return DefaultZoomLevelRequirements::MAXIMUM;
    }

    /**
     * json mode has always served a whole number inside the range of the constraint but not a multiple of its unit.
     *
     * @param array<string, mixed> $knownValues
     */
    private function readWholeNumber(
        array $knownValues,
        string $mapKey,
        Constraint $constraint,
        int $minimum,
        int $maximum,
        string $mapLabel,
        PivotMessages $messages,
        PivotReadingMode $readingMode,
    ): int {
        [$defaultValue, $defaultValueUnit] = self::MAP_DEFAULT_VALUES[$mapKey];
        $defaultWholeNumber = (int) $defaultValue;
        $mapKeyPath = self::mapKeyPath($mapLabel, $mapKey);
        if (!array_key_exists($mapKey, $knownValues)) {
            self::warnAboutAbsentValueWithDefault($readingMode, $mapKeyPath, $defaultValue, $defaultValueUnit, $messages);

            return $defaultWholeNumber;
        }

        $value = $knownValues[$mapKey];
        $violationMessages = $this->valueChecker->listViolationMessages($value, $constraint);
        if ([] === $violationMessages) {
            return $value;
        }

        $valueRead = self::describeValueRead($value, $defaultValueUnit);
        $violationMessagesWithValueRead = array_map(static fn(string $violationMessage): string => $violationMessage . $valueRead, $violationMessages);
        $keptValueContext = $messages->keptValueContext;
        if (null !== $keptValueContext && is_int($value) && $value >= $minimum && $value <= $maximum) {
            $messages->addWarningWithConsequence($mapKeyPath, $violationMessagesWithValueRead, $keptValueContext->describeConsequenceOfAKeptValue());

            return $value;
        }

        $messages->addViolations(
            $readingMode,
            $mapKeyPath,
            $violationMessagesWithValueRead,
            sprintf(self::DEFAULT_VALUE_APPLIED_MESSAGE, $defaultValue, $defaultValueUnit),
        );

        return $defaultWholeNumber;
    }

    private static function isServedAndOpenedByTheAdministration(mixed $mapName): bool
    {
        return is_string($mapName) && self::isServedByTheMapRoute($mapName) && self::isOpenedByTheAdministrationAddresses($mapName);
    }

    /**
     * json mode finds a map by the name in its public address, which the route matches as a whole.
     */
    private static function isServedByTheMapRoute(string $mapName): bool
    {
        if (in_array($mapName, self::MAP_NAMES_RESOLVED_BY_BROWSERS, true)) {
            return false;
        }

        $mapRoutePattern = sprintf('{^(?:%s)\z}su', MapController::MAP_NAME_ROUTE_REQUIREMENT);

        return 1 === preg_match($mapRoutePattern, $mapName);
    }

    /**
     * The router reads the text "%2F" of a name as "/" and refuses to generate an address for it: the administration
     * could not open such a map. json mode serves it at the address typed with "%252F". Asks the router's generator
     * rather than listing such texts.
     */
    private static function isOpenedByTheAdministrationAddresses(string $mapName): bool
    {
        /** @var UrlGenerator|null $mapNameSegmentUrlGenerator */
        static $mapNameSegmentUrlGenerator = null;
        $mapNameSegmentUrlGenerator ??= self::createMapNameSegmentUrlGenerator();

        try {
            $generatedPath = $mapNameSegmentUrlGenerator->generate(self::MAP_NAME_SEGMENT_ROUTE_NAME, ['mapName' => $mapName]);
        } catch (InvalidParameterException) {
            return false;
        }

        return '/' . $mapName === rawurldecode($generatedPath);
    }

    private static function createMapNameSegmentUrlGenerator(): UrlGenerator
    {
        $mapNameSegmentRoutes = new RouteCollection();
        $mapNameSegmentRoutes->add(self::MAP_NAME_SEGMENT_ROUTE_NAME, new Route(
            '/{mapName}',
            requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT],
        ));

        return new UrlGenerator($mapNameSegmentRoutes, new RequestContext());
    }

    private static function describeMapPositionInFile(int $mapRank): string
    {
        return sprintf('%s carte du fichier', self::formatOrdinal($mapRank));
    }

    private static function describeMapInFile(string $mapName, int $mapRank): string
    {
        return sprintf('%s (%s du fichier)', self::describeMapByName($mapName), self::formatOrdinal($mapRank));
    }

    private static function formatOrdinal(int $rank): string
    {
        return 1 === $rank ? '1re' : $rank . 'e';
    }

    /**
     * The constraint speaks in the unit of the form, while the file holds a smaller unit: the message adds the value read.
     */
    private static function describeValueRead(mixed $value, string $unit): string
    {
        return is_int($value) ? sprintf(' (valeur lue : %d%s)', $value, $unit) : '';
    }

    private static function warnAboutAbsentValueWithDefault(PivotReadingMode $readingMode, string $path, int|float $defaultValue, string $defaultValueUnit, PivotMessages $messages): void
    {
        self::warnAboutAbsentValue($readingMode, $path, sprintf(self::ABSENT_VALUE_DEFAULT_APPLIED_MESSAGE, $defaultValue, $defaultValueUnit), $messages);
    }

    /**
     * json mode has always applied the default of an absent value without a warning.
     */
    private static function warnAboutAbsentValue(PivotReadingMode $readingMode, string $path, string $message, PivotMessages $messages): void
    {
        match ($readingMode) {
            PivotReadingMode::Strict => $messages->addWarning($path, $message),
            PivotReadingMode::Tolerant => null,
        };
    }
}
