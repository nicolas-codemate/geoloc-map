<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotKeptValueContext;
use App\Enum\PivotReadingMode;
use App\Model\MapConfigurationImportAnalysisResult;
use App\Model\PivotMapNameRegistry;
use App\Model\PivotMessages;
use App\Model\PivotTolerantReadingResult;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Applies the rules of the administration forms to a decoded GEOLOC_OBJECTS value: any error refuses every map,
 * warnings report the defaults applied and the keys ignored. Messages never print a URL nor a query parameter value.
 *
 * The tolerant reading applies the same rules to one map: an invalid value gets its default, an invalid day, slot,
 * rule or object is dropped, and each of them is a warning. The map, its time rules and its objects are each read by
 * one validator, which takes the reading mode. The tolerant reading of the whole file gives the maps json mode serves,
 * for their first import into the base.
 */
final readonly class PivotMapConfigurationValidator
{
    private const string ROOT_PATH = 'fichier';

    private const string ROOT_NOT_A_LIST_MESSAGE = 'La racine du fichier doit être un tableau de cartes.';

    private const string NO_MAP_MESSAGE = 'Le fichier ne contient aucune carte.';

    private const string ROOT_OBJECT_READ_AS_A_LIST_MESSAGE = "Les valeurs de l'objet sont lues comme les cartes, comme en mode json.";

    private const string NO_MAP_SERVED_IN_JSON_MODE_MESSAGE = "Aucune carte du fichier ne peut être importée : chacune est ignorée, pour la raison donnée par son avertissement.";

    private PivotTimeRulesValidator $timeRulesValidator;

    private PivotMapSectionValidator $mapSectionValidator;

    public function __construct(ValidatorInterface $validator)
    {
        $valueChecker = new PivotValueChecker($validator);
        $this->timeRulesValidator = new PivotTimeRulesValidator($valueChecker);
        $this->mapSectionValidator = new PivotMapSectionValidator(
            $valueChecker,
            $this->timeRulesValidator,
            new PivotObjectsValidator($valueChecker),
        );
    }

    public function validate(mixed $decodedMapConfigurations): MapConfigurationImportAnalysisResult
    {
        return $this->readFile($decodedMapConfigurations, PivotReadingMode::Strict, new PivotMessages());
    }

    /**
     * The restoration of a backup refuses what the import refuses, except the values json mode keeps, which are warnings.
     */
    public function validateBackup(mixed $decodedMapConfigurations): MapConfigurationImportAnalysisResult
    {
        return $this->readFile(
            $decodedMapConfigurations,
            PivotReadingMode::Strict,
            new PivotMessages(PivotKeptValueContext::BackupRestore),
        );
    }

    /**
     * Reads the whole file the way json mode serves it: a map json mode never serves is a warning, not an error, and so
     * is every value json mode replaces, drops or keeps although the import refuses it. Refuses the file only when no
     * map is left.
     */
    public function readFileTolerantly(mixed $decodedMapConfigurations): MapConfigurationImportAnalysisResult
    {
        return $this->readFile($decodedMapConfigurations, PivotReadingMode::Tolerant, new PivotMessages(PivotKeptValueContext::GeolocObjectsImport));
    }

    public static function describeMapByName(string $mapName): string
    {
        return PivotMapSectionValidator::describeMapByName($mapName);
    }

    /**
     * Reads one map the way the import does, but never refuses it: the map was found by its name, so the name is not checked.
     *
     * @param array<mixed> $mapConfiguration
     */
    public function readMapTolerantly(array $mapConfiguration, string $mapName, PivotKeptValueContext $keptValueContext): PivotTolerantReadingResult
    {
        $messages = new PivotMessages($keptValueContext);
        $normalizedMapConfiguration = $this->mapSectionValidator->readMapByName($mapConfiguration, $mapName, $messages);

        return new PivotTolerantReadingResult($normalizedMapConfiguration, $messages->getWarnings());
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
            PivotMapSectionValidator::mapKeyPath(self::describeMapByName($mapName), 'time_ranges'),
            $messages,
            PivotReadingMode::Tolerant,
        );

        return new PivotTolerantReadingResult($normalizedTimeRules, $messages->getWarnings());
    }

    /**
     * @param list<string> $warnings
     */
    public static function refuseFile(string $message, array $warnings = []): MapConfigurationImportAnalysisResult
    {
        return new MapConfigurationImportAnalysisResult(
            errors: [PivotMessages::formatMessage(self::ROOT_PATH, $message)],
            warnings: $warnings,
            normalizedMapConfigurations: [],
        );
    }

    private function readFile(mixed $decodedMapConfigurations, PivotReadingMode $readingMode, PivotMessages $messages): MapConfigurationImportAnalysisResult
    {
        $rootIsRefused = !is_array($decodedMapConfigurations) || match ($readingMode) {
            PivotReadingMode::Strict => !array_is_list($decodedMapConfigurations),
            PivotReadingMode::Tolerant => false,
        };
        if ($rootIsRefused) {
            return self::refuseFile(self::ROOT_NOT_A_LIST_MESSAGE);
        }

        if ([] === $decodedMapConfigurations) {
            return self::refuseFile(self::NO_MAP_MESSAGE);
        }

        if (!array_is_list($decodedMapConfigurations)) {
            $messages->addWarningWithConsequence(self::ROOT_PATH, [self::ROOT_NOT_A_LIST_MESSAGE], self::ROOT_OBJECT_READ_AS_A_LIST_MESSAGE);
        }

        $normalizedMapConfigurations = [];
        $mapNameRegistry = new PivotMapNameRegistry();

        foreach (array_values($decodedMapConfigurations) as $mapIndex => $mapConfiguration) {
            $normalizedMapConfiguration = $this->mapSectionValidator->readMapInFile($mapConfiguration, $mapIndex + 1, $mapNameRegistry, $messages, $readingMode);
            if (null !== $normalizedMapConfiguration) {
                $normalizedMapConfigurations[] = $normalizedMapConfiguration;
            }
        }

        if ($messages->hasErrors()) {
            return new MapConfigurationImportAnalysisResult(
                errors: $messages->getErrors(),
                warnings: $messages->getWarnings(),
                normalizedMapConfigurations: [],
            );
        }

        if ([] === $normalizedMapConfigurations) {
            return self::refuseFile(self::NO_MAP_SERVED_IN_JSON_MODE_MESSAGE, $messages->getWarnings());
        }

        return new MapConfigurationImportAnalysisResult(
            errors: [],
            warnings: $messages->getWarnings(),
            normalizedMapConfigurations: $normalizedMapConfigurations,
        );
    }
}
