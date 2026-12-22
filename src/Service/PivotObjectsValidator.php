<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\PivotReadingMode;
use App\Model\PivotMessages;
use App\Model\PivotNameRegistry;
use App\Validator\CoordinateJsonPathRequirements;
use App\Validator\GeolocatedObjectNameRequirements;
use App\Validator\GeolocatedObjectUrlRequirements;
use App\Validator\HttpSourceRequirements;
use App\Validator\QueryParameterKeyRequirements;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Url;

/**
 * Reads the objects of one map in GEOLOC_OBJECTS. The tolerant reading drops an invalid object and keeps a URL that is
 * not absolute.
 */
final readonly class PivotObjectsValidator
{
    private const array OBJECT_KEYS = ['name', 'url', 'query_params', 'latitude_json_path', 'longitude_json_path', 'enable_sandbox'];

    private const array HTTP_SOURCE_STRING_KEYS = [
        'url' => GeolocatedObjectUrlRequirements::NOT_A_STRING_MESSAGE,
        'latitude_json_path' => CoordinateJsonPathRequirements::NOT_A_STRING_MESSAGE,
        'longitude_json_path' => CoordinateJsonPathRequirements::NOT_A_STRING_MESSAGE,
    ];

    private const string OBJECTS_NOT_A_LIST_MESSAGE = 'les objets doivent être une liste.';

    private const string OBJECT_IGNORED_MESSAGE = "L'objet est ignoré.";

    private const string OBJECTS_IGNORED_MESSAGE = 'Les objets sont ignorés.';

    public function __construct(
        private PivotValueChecker $valueChecker,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function readObjects(mixed $objects, string $objectsPath, PivotMessages $messages, PivotReadingMode $readingMode): array
    {
        if (!is_array($objects) || !array_is_list($objects)) {
            $messages->addErrorOrWarning($readingMode, $objectsPath, self::OBJECTS_NOT_A_LIST_MESSAGE, self::OBJECTS_IGNORED_MESSAGE);

            return [];
        }

        return match ($readingMode) {
            PivotReadingMode::Strict => $this->validateEveryObject($objects, $objectsPath, $messages),
            PivotReadingMode::Tolerant => $this->keepReadableObjects($objects, $objectsPath, $messages),
        };
    }

    /**
     * @param list<mixed> $objects
     *
     * @return list<array<string, mixed>>
     */
    private function validateEveryObject(array $objects, string $objectsPath, PivotMessages $messages): array
    {
        $normalizedObjects = [];
        $objectNameRegistry = new PivotNameRegistry();
        foreach ($objects as $objectIndex => $object) {
            $objectPath = sprintf('%s[%d]', $objectsPath, $objectIndex);
            $normalizedObjects[] = $this->validateObject($object, $objectPath, $objectIndex, $objectNameRegistry, $messages);
        }

        return $normalizedObjects;
    }

    /**
     * @param list<mixed> $objects
     *
     * @return list<array<string, mixed>>
     */
    private function keepReadableObjects(array $objects, string $objectsPath, PivotMessages $messages): array
    {
        $keptObjects = [];
        $objectNameRegistry = new PivotNameRegistry();
        foreach ($objects as $objectIndex => $object) {
            $objectPath = sprintf('%s[%d]', $objectsPath, $objectIndex);
            $objectNameRegistryBeforeThisObject = clone $objectNameRegistry;
            $objectMessages = new PivotMessages($messages->keptValueContext);
            $normalizedObject = $this->validateObject($object, $objectPath, $objectIndex, $objectNameRegistry, $objectMessages);

            $messages->appendWarningsFrom($objectMessages);

            if (!$objectMessages->hasErrors()) {
                $keptObjects[] = $normalizedObject;

                continue;
            }

            $objectNameRegistry = $objectNameRegistryBeforeThisObject;
            $messages->appendErrorsAsWarnings($objectMessages, self::OBJECT_IGNORED_MESSAGE);
        }

        return $keptObjects;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateObject(mixed $object, string $objectPath, int $objectIndex, PivotNameRegistry $objectNameRegistry, PivotMessages $messages): array
    {
        if (!PivotValueChecker::isJsonObject($object)) {
            $messages->addError($objectPath, "l'objet géolocalisé doit être un objet JSON.");

            return [];
        }

        $this->valueChecker->warnAboutUnknownKeys($object, self::OBJECT_KEYS, $objectPath, $messages);
        $normalizedObject = PivotValueChecker::keepKnownKeysWithAValue($object, self::OBJECT_KEYS);

        $objectName = $normalizedObject['name'] ?? null;
        $objectNameIsValid = $this->valueChecker->reportViolations($objectName, new GeolocatedObjectNameRequirements(), $objectPath . '.name', $messages);
        if ($objectNameIsValid && is_string($objectName)) {
            $objectNameRegistry->registerOrReportDuplicate($objectName, $objectPath . '.name', sprintf('objects[%d]', $objectIndex), $messages);
        }

        $this->validateSource($normalizedObject, $objectPath, $messages);

        if (array_key_exists('query_params', $normalizedObject)) {
            $this->validateQueryParameters($normalizedObject['query_params'], $objectPath . '.query_params', $messages);

            if ([] === $normalizedObject['query_params']) {
                unset($normalizedObject['query_params']);
            }
        }

        return $normalizedObject;
    }

    /**
     * @param array<string, mixed> $normalizedObject
     */
    private function validateSource(array $normalizedObject, string $objectPath, PivotMessages $messages): void
    {
        $sandboxEnabled = $normalizedObject['enable_sandbox'] ?? false;
        if (!is_bool($sandboxEnabled)) {
            $messages->addError($objectPath . '.enable_sandbox', 'le mode simulation doit valoir true ou false.');

            return;
        }

        if ($sandboxEnabled) {
            foreach (self::HTTP_SOURCE_STRING_KEYS as $sourceKey => $notAStringMessage) {
                $sourceValue = $normalizedObject[$sourceKey] ?? null;
                if (null !== $sourceValue && !is_string($sourceValue)) {
                    $messages->addError($objectPath . '.' . $sourceKey, $notAStringMessage);
                }
            }

            return;
        }

        foreach (HttpSourceRequirements::constraintsByPivotKey() as $pivotKey => $constraint) {
            $this->validateSourceValue($normalizedObject[$pivotKey] ?? null, $constraint, $objectPath . '.' . $pivotKey, $messages);
        }
    }

    /**
     * A text that is not an absolute URL, for example one holding a space, has always been requested as it is in json mode.
     */
    private function validateSourceValue(mixed $sourceValue, Constraint $constraint, string $sourceValuePath, PivotMessages $messages): void
    {
        $keptValueContext = $messages->keptValueContext;

        foreach ($this->valueChecker->findViolations($sourceValue, $constraint) as $violation) {
            $violationMessage = (string) $violation->getMessage();

            if (null !== $keptValueContext && Url::INVALID_URL_ERROR === $violation->getCode()) {
                $messages->addWarningWithConsequence($sourceValuePath, [$violationMessage], $keptValueContext->describeConsequenceOfAKeptValue());

                continue;
            }

            $messages->addError($sourceValuePath, $violationMessage);
        }
    }

    private function validateQueryParameters(mixed $queryParameters, string $queryParametersPath, PivotMessages $messages): void
    {
        if (!is_array($queryParameters)) {
            $messages->addError($queryParametersPath, 'les paramètres doivent être un objet JSON.');

            return;
        }

        foreach ($queryParameters as $queryParameterKey => $queryParameterValue) {
            $queryParameterKeyAsString = (string) $queryParameterKey;
            $this->valueChecker->reportViolations($queryParameterKeyAsString, new QueryParameterKeyRequirements(), $queryParametersPath, $messages);

            if (self::containsNonFiniteNumber([$queryParameterValue])) {
                $messages->addError(
                    $queryParametersPath . '.' . $queryParameterKeyAsString,
                    'la valeur contient un nombre trop grand pour être enregistré.',
                );
            }
        }
    }

    /**
     * @param array<mixed> $values
     */
    private static function containsNonFiniteNumber(array $values): bool
    {
        foreach ($values as $value) {
            if (is_float($value) && !is_finite($value)) {
                return true;
            }
            if (is_array($value) && self::containsNonFiniteNumber($value)) {
                return true;
            }
        }

        return false;
    }
}
