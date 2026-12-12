<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Exception\StaleConfigurationImportException;
use App\Repository\MapDefinitionRepository;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use JsonException;
use LogicException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

/**
 * Replaces every stored map with the maps of the file, never merges them: a stored map missing from the file is deleted.
 * A map of the file keeps the manual closure of the stored map of the same name.
 */
final readonly class MapConfigurationImporter
{
    private const string BYTE_ORDER_MARK_MESSAGE = "Le fichier doit être encodé en UTF-8 sans marque d'ordre des octets (BOM) : enregistrez-le de nouveau en UTF-8.";

    // UTF-8, UTF-16 little endian, UTF-16 big endian: json mode refuses these files too, so the import does not strip the mark.
    private const array BYTE_ORDER_MARKS = ["\xEF\xBB\xBF", "\xFF\xFE", "\xFE\xFF"];

    public function __construct(
        private PivotMapConfigurationValidator $pivotMapConfigurationValidator,
        private MapDefinitionRepository $mapDefinitionRepository,
        private StoredMapPivotReader $storedMapPivotReader,
        private MapDefinitionConverter $mapDefinitionConverter,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private GeolocationSourceStatusStore $geolocationSourceStatusStore,
        private MapConfigurationChangeDescriber $mapConfigurationChangeDescriber,
    ) {
    }

    /**
     * Applies no size limit: ConfigurationImportType limits the administration upload, while the console imports a file of any size.
     */
    public function analyseFileContents(string $fileContents): MapConfigurationImportAnalysis
    {
        if ($this->startsWithByteOrderMark($fileContents)) {
            return $this->refuseFile(self::BYTE_ORDER_MARK_MESSAGE);
        }

        try {
            $decodedConfiguration = json_decode($fileContents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            return $this->refuseFile(self::describeJsonError($jsonException));
        }

        return $this->analyseDecodedConfiguration($decodedConfiguration);
    }

    public function analyseDecodedConfiguration(mixed $decodedConfiguration): MapConfigurationImportAnalysis
    {
        $validationResult = $this->pivotMapConfigurationValidator->validate($decodedConfiguration);

        return new MapConfigurationImportAnalysis(
            errors: $validationResult->errors,
            warnings: $validationResult->warnings,
            normalizedMapConfigurations: $validationResult->acceptedMapConfigurations,
        );
    }

    /**
     * The maps of the file in the shape a stored map is read back with, so they can be compared with a stored map or a snapshot.
     *
     * @return list<array<string, mixed>>
     */
    public function convertToStoredPivots(MapConfigurationImportAnalysis $analysis): array
    {
        if ($analysis->hasErrors()) {
            throw new LogicException('An import analysis with errors cannot be converted.');
        }

        return array_map(
            fn(array $normalizedMapConfiguration): array => $this->convertToStoredPivot($normalizedMapConfiguration),
            $analysis->normalizedMapConfigurations,
        );
    }

    /**
     * Decrypts the stored objects to compare them with the file. Matches maps by exact name, since the public URL of a map is case-sensitive.
     */
    public function buildPreview(MapConfigurationImportAnalysis $analysis): MapConfigurationImportPreview
    {
        if ($analysis->hasErrors()) {
            throw new LogicException('An import analysis with errors has no preview.');
        }

        // Taken before the stored maps are read, so a change made while the preview is built makes the replacement fail too.
        $configurationFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();
        $storedMapsByName = $this->readStoredMapsByName();

        $addedMapNames = [];
        $modifiedMaps = [];
        $unchangedMapNames = [];
        $notes = [];
        $importedMapNameSet = [];

        foreach ($analysis->normalizedMapConfigurations as $normalizedMapConfiguration) {
            $mapName = $normalizedMapConfiguration['mapName'];
            $importedMapNameSet[$mapName] = true;
            $storedMap = $storedMapsByName[$mapName] ?? null;

            if (null === $storedMap) {
                $addedMapNames[] = $mapName;

                continue;
            }

            // The objects that cannot be decrypted cannot be compared: the map is reported as modified rather than unchanged.
            if ([] !== $storedMap['unreadableObjectNames']) {
                $modifiedMaps[] = new ModifiedMapPreview($mapName, []);
                foreach ($storedMap['unreadableObjectNames'] as $unreadableObjectName) {
                    $notes[] = sprintf(
                        "carte « %s » : l'objet « %s » ne peut pas être déchiffré, la carte est comptée comme modifiée.",
                        $mapName,
                        $unreadableObjectName,
                    );
                }

                continue;
            }

            $importedPivotMapConfiguration = $this->convertToStoredPivot($normalizedMapConfiguration);
            if ($storedMap['pivotMapConfiguration'] === $importedPivotMapConfiguration) {
                $unchangedMapNames[] = $mapName;

                continue;
            }

            $modifiedMaps[] = new ModifiedMapPreview(
                $mapName,
                $this->mapConfigurationChangeDescriber->describeChanges($storedMap['pivotMapConfiguration'], $importedPivotMapConfiguration),
            );
        }

        $deletedMapNames = [];
        foreach (array_keys($storedMapsByName) as $storedMapName) {
            if (!isset($importedMapNameSet[$storedMapName])) {
                // An array key turns a numeric map name such as "2024" into an integer.
                $deletedMapNames[] = (string) $storedMapName;
            }
        }

        return new MapConfigurationImportPreview(
            addedMapNames: $addedMapNames,
            modifiedMaps: $modifiedMaps,
            deletedMapNames: $deletedMapNames,
            unchangedMapNames: $unchangedMapNames,
            notes: $notes,
            configurationFingerprint: $configurationFingerprint,
        );
    }

    /**
     * Deletes the maps through a DQL DELETE, so a base whose objects cannot be decrypted can still be replaced.
     * Any failure rolls the whole replacement back and closes the EntityManager.
     * Once committed, clears the source state of every replaced and imported object, even of an object the file leaves unchanged.
     *
     * @throws StaleConfigurationImportException when the stored configuration no longer has the expected fingerprint
     * @throws DatabaseException|ORMException|KeyManagementExceptionInterface when the base cannot be written or a query parameter cannot be encrypted
     */
    public function replaceConfiguration(MapConfigurationImportAnalysis $analysis, string $expectedConfigurationFingerprint): void
    {
        if ($analysis->hasErrors()) {
            throw new LogicException('An import analysis with errors cannot replace the stored configuration.');
        }

        $importedAt = $this->clock->now();

        /** @var list<array{mapName: string, objectNames: list<string>}> $objectNamesOfEveryReplacedOrImportedMap */
        $objectNamesOfEveryReplacedOrImportedMap = $this->entityManager->wrapInTransaction(function () use ($analysis, $expectedConfigurationFingerprint, $importedAt): array {
            if ($this->mapDefinitionRepository->computeConfigurationFingerprint() !== $expectedConfigurationFingerprint) {
                throw new StaleConfigurationImportException();
            }

            $objectNamesOfEveryReplacedMap = $this->findObjectNamesOfEveryStoredMap();
            $manualClosuresByMapName = $this->mapDefinitionRepository->findManualClosuresKeyedByMapName();
            $this->mapDefinitionRepository->deleteAllMapDefinitions();
            $this->entityManager->clear();

            $objectNamesOfEveryImportedMap = [];
            foreach ($analysis->normalizedMapConfigurations as $normalizedMapConfiguration) {
                $importedMapDefinition = $this->mapDefinitionConverter->toMapDefinition($normalizedMapConfiguration, $importedAt);
                $manualClosureOfSameNameMap = $manualClosuresByMapName[$importedMapDefinition->getName()] ?? null;
                if (null !== $manualClosureOfSameNameMap) {
                    $importedMapDefinition->closeManually($manualClosureOfSameNameMap->startedAt, $manualClosureOfSameNameMap->reopensAt);
                }
                $this->entityManager->persist($importedMapDefinition);
                $objectNamesOfEveryImportedMap[] = $this->listObjectNamesOfImportedMap($importedMapDefinition);
            }

            return [...$objectNamesOfEveryReplacedMap, ...$objectNamesOfEveryImportedMap];
        });

        foreach ($this->mergeObjectNamesByMapName($objectNamesOfEveryReplacedOrImportedMap) as $objectNamesOfMap) {
            $this->geolocationSourceStatusStore->forgetEach($objectNamesOfMap['mapName'], $objectNamesOfMap['objectNames']);
        }
    }

    /**
     * @param list<array{mapName: string, objectNames: list<string>}> $objectNamesOfEveryMap
     *
     * @return list<array{mapName: string, objectNames: list<string>}>
     */
    private function mergeObjectNamesByMapName(array $objectNamesOfEveryMap): array
    {
        $mergedObjectNamesByMapName = [];
        foreach ($objectNamesOfEveryMap as $objectNamesOfMap) {
            $mapName = $objectNamesOfMap['mapName'];
            $mergedObjectNamesByMapName[$mapName] = [
                'mapName' => $mapName,
                'objectNames' => array_values(array_unique([
                    ...$mergedObjectNamesByMapName[$mapName]['objectNames'] ?? [],
                    ...$objectNamesOfMap['objectNames'],
                ])),
            ];
        }

        return array_values($mergedObjectNamesByMapName);
    }

    /**
     * Reads the names only, so no object is decrypted.
     *
     * @return list<array{mapName: string, objectNames: list<string>}>
     */
    private function findObjectNamesOfEveryStoredMap(): array
    {
        $objectNamesByMapDefinitionId = $this->mapDefinitionRepository->findGeolocatedObjectNamesByMapDefinitionId();

        return array_map(
            static fn(array $mapSummary): array => [
                'mapName' => $mapSummary['name'],
                'objectNames' => $objectNamesByMapDefinitionId[$mapSummary['id']] ?? [],
            ],
            $this->mapDefinitionRepository->findMapSummaries(),
        );
    }

    /**
     * @return array{mapName: string, objectNames: list<string>}
     */
    private function listObjectNamesOfImportedMap(MapDefinition $importedMapDefinition): array
    {
        return [
            'mapName' => $importedMapDefinition->getName(),
            'objectNames' => array_map(
                static fn(GeolocatedObjectDefinition $importedObject): string => $importedObject->getName(),
                $importedMapDefinition->getGeolocatedObjects()->getValues(),
            ),
        ];
    }

    private function startsWithByteOrderMark(string $fileContents): bool
    {
        return array_any(
            self::BYTE_ORDER_MARKS,
            static fn(string $byteOrderMark): bool => str_starts_with($fileContents, $byteOrderMark),
        );
    }

    private static function describeJsonError(JsonException $jsonException): string
    {
        $cause = match ($jsonException->getCode()) {
            JSON_ERROR_SYNTAX => 'erreur de syntaxe',
            JSON_ERROR_UTF8 => 'caractères qui ne sont pas en UTF-8',
            JSON_ERROR_UTF16 => 'caractère UTF-16 invalide',
            JSON_ERROR_CTRL_CHAR => 'caractère de contrôle inattendu',
            JSON_ERROR_DEPTH => 'imbrication trop profonde',
            JSON_ERROR_STATE_MISMATCH => 'structure incohérente',
            JSON_ERROR_INVALID_PROPERTY_NAME => 'nom de clé invalide',
            default => 'contenu illisible',
        };

        $position = '';
        if (1 === preg_match('/near location (\d+):(\d+)/', $jsonException->getMessage(), $locationMatches)) {
            $position = sprintf(' à la ligne %d, colonne %d', $locationMatches[1], $locationMatches[2]);
        }

        return sprintf("Le fichier n'est pas un JSON valide\u{202F}: %s%s.", $cause, $position);
    }

    private function refuseFile(string $message): MapConfigurationImportAnalysis
    {
        return new MapConfigurationImportAnalysis(
            errors: [PivotMapConfigurationValidator::formatFileMessage($message)],
            warnings: [],
            normalizedMapConfigurations: [],
        );
    }

    /**
     * @return array<string, array{pivotMapConfiguration: array<string, mixed>, unreadableObjectNames: list<string>}>
     */
    private function readStoredMapsByName(): array
    {
        $storedMapsByName = [];

        foreach ($this->storedMapPivotReader->readAll() as $storedMapPivot) {
            $unreadableObjectNames = array_map(
                static fn(UnreadableGeolocatedObject $unreadableGeolocatedObject): string => $unreadableGeolocatedObject->name,
                $storedMapPivot->unreadableGeolocatedObjects,
            );

            $storedMapsByName[$storedMapPivot->mapName] = [
                'pivotMapConfiguration' => $storedMapPivot->pivotMapConfiguration,
                'unreadableObjectNames' => $unreadableObjectNames,
            ];
        }

        return $storedMapsByName;
    }

    /**
     * Goes through an unsaved MapDefinition, so the file's map takes the shape a stored map is read back with.
     *
     * @param array<string, mixed> $normalizedMapConfiguration
     *
     * @return array<string, mixed>
     */
    private function convertToStoredPivot(array $normalizedMapConfiguration): array
    {
        $importedMapDefinition = $this->mapDefinitionConverter->toMapDefinition($normalizedMapConfiguration, $this->clock->now());

        return $this->mapDefinitionConverter->toPivot($importedMapDefinition, $importedMapDefinition->getGeolocatedObjects()->getValues());
    }
}
