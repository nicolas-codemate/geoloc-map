<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotReadingMode;
use App\Model\PivotMessages;
use App\Model\PivotNameRegistry;
use App\Model\PivotTolerantReadingResult;
use App\Model\PivotValidationResult;
use App\Validator\MapNameRequirements;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Applies the rules of the administration forms to a decoded GEOLOC_OBJECTS value: any error refuses every map,
 * warnings report the defaults applied and the keys ignored. Messages never print a URL nor a query parameter value.
 *
 * The tolerant reading applies the same rules to one map: an invalid value gets its default, an invalid day, slot,
 * rule or object is dropped, and each of them is a warning. The map, its time rules and its objects are each read by
 * one validator, which takes the reading mode.
 */
final readonly class PivotMapConfigurationValidator
{
    private const string ROOT_PATH = 'fichier';

    private PivotValueChecker $valueChecker;

    private PivotTimeRulesValidator $timeRulesValidator;

    private PivotMapSectionValidator $mapSectionValidator;

    public function __construct(ValidatorInterface $validator)
    {
        $this->valueChecker = new PivotValueChecker($validator);
        $this->timeRulesValidator = new PivotTimeRulesValidator($this->valueChecker);
        $this->mapSectionValidator = new PivotMapSectionValidator(
            $this->valueChecker,
            $this->timeRulesValidator,
            new PivotObjectsValidator($this->valueChecker),
        );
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
            $normalizedMapConfiguration = $this->mapSectionValidator->validateMapInFile(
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

    /**
     * Reads one map the way the import does, but never refuses it: the map was found by its name, so the name is not checked.
     *
     * @param array<mixed> $mapConfiguration
     */
    public function readMapTolerantly(array $mapConfiguration, string $mapName): PivotTolerantReadingResult
    {
        $messages = new PivotMessages();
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
}
