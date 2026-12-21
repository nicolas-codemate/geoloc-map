<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotKeptValueContext;
use App\Enum\PivotReadingMode;
use App\Model\PivotMessages;
use App\Model\PivotNameRegistry;
use App\Model\PivotServedMapNameRegistry;
use App\Model\PivotTolerantReadingResult;
use App\Model\PivotValidationResult;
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

    public function validate(mixed $decodedMapConfigurations): PivotValidationResult
    {
        return $this->validateFile($decodedMapConfigurations, PivotReadingMode::Strict, new PivotMessages());
    }

    /**
     * Reads a backup the way the import does, except for the four values json mode keeps as they are: a map name, a
     * refresh interval, a last known position max age and an object URL are kept with a warning.
     */
    public function validateBackup(mixed $decodedMapConfigurations): PivotValidationResult
    {
        return $this->validateFile(
            $decodedMapConfigurations,
            PivotReadingMode::StrictKeepingJsonModeValues,
            new PivotMessages(PivotKeptValueContext::BackupRestore),
        );
    }

    /**
     * Reads the whole file the way json mode serves it: a map json mode never serves is a warning, not an error, and so
     * is every value json mode replaces, drops or keeps although the import refuses it. Refuses the file only when no
     * map is left.
     */
    public function readFileTolerantly(mixed $decodedMapConfigurations): PivotValidationResult
    {
        if (!is_array($decodedMapConfigurations)) {
            return new PivotValidationResult([], [self::formatFileMessage(self::ROOT_NOT_A_LIST_MESSAGE)], []);
        }

        if ([] === $decodedMapConfigurations) {
            return new PivotValidationResult([], [self::formatFileMessage(self::NO_MAP_MESSAGE)], []);
        }

        $messages = new PivotMessages(PivotKeptValueContext::GeolocObjectsImport);
        if (!array_is_list($decodedMapConfigurations)) {
            $messages->addWarning(self::ROOT_PATH, self::ROOT_NOT_A_LIST_MESSAGE . ' ' . self::ROOT_OBJECT_READ_AS_A_LIST_MESSAGE);
        }

        $normalizedMapConfigurations = [];
        $servedMapNameRegistry = new PivotServedMapNameRegistry();

        foreach (array_values($decodedMapConfigurations) as $mapIndex => $mapConfiguration) {
            $normalizedMapConfiguration = $this->mapSectionValidator->readMapInFileTolerantly($mapConfiguration, $mapIndex + 1, $servedMapNameRegistry, $messages);
            if (null !== $normalizedMapConfiguration) {
                $normalizedMapConfigurations[] = $normalizedMapConfiguration;
            }
        }

        if ([] === $normalizedMapConfigurations) {
            return new PivotValidationResult([], [self::formatFileMessage(self::NO_MAP_SERVED_IN_JSON_MODE_MESSAGE)], $messages->getWarnings());
        }

        return new PivotValidationResult($normalizedMapConfigurations, [], $messages->getWarnings());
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

    public static function formatFileMessage(string $message): string
    {
        return PivotMessages::formatMessage(self::ROOT_PATH, $message);
    }

    private function validateFile(mixed $decodedMapConfigurations, PivotReadingMode $readingMode, PivotMessages $messages): PivotValidationResult
    {
        if (!is_array($decodedMapConfigurations) || !array_is_list($decodedMapConfigurations)) {
            return new PivotValidationResult([], [self::formatFileMessage(self::ROOT_NOT_A_LIST_MESSAGE)], []);
        }

        if ([] === $decodedMapConfigurations) {
            return new PivotValidationResult([], [self::formatFileMessage(self::NO_MAP_MESSAGE)], []);
        }

        $normalizedMapConfigurations = [];
        $mapNameRegistry = new PivotNameRegistry();

        foreach ($decodedMapConfigurations as $mapIndex => $mapConfiguration) {
            $normalizedMapConfiguration = $this->mapSectionValidator->validateMapInFile($mapConfiguration, $mapIndex + 1, $mapNameRegistry, $messages, $readingMode);
            if (null !== $normalizedMapConfiguration) {
                $normalizedMapConfigurations[] = $normalizedMapConfiguration;
            }
        }

        if ($messages->hasErrors()) {
            return new PivotValidationResult([], $messages->getErrors(), $messages->getWarnings());
        }

        return new PivotValidationResult($normalizedMapConfigurations, [], $messages->getWarnings());
    }
}
