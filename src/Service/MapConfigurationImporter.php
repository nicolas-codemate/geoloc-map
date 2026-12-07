<?php

declare(strict_types=1);

namespace App\Service;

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
 */
final readonly class MapConfigurationImporter
{
    public const int MAXIMUM_FILE_SIZE_IN_BYTES = 1_048_576;

    public const string FILE_TOO_LARGE_MESSAGE = 'Le fichier dépasse la taille maximale de 1 Mo.';

    private const string BYTE_ORDER_MARK_MESSAGE = "Le fichier doit être encodé en UTF-8 sans marque d'ordre des octets (BOM) : enregistrez-le de nouveau en UTF-8.";

    // UTF-8, UTF-16 little endian, UTF-16 big endian: json mode refuses these files too, so the import does not strip the mark.
    private const array BYTE_ORDER_MARKS = ["\xEF\xBB\xBF", "\xFF\xFE", "\xFE\xFF"];

    public function __construct(
        private PivotMapConfigurationValidator $pivotMapConfigurationValidator,
        private MapDefinitionRepository $mapDefinitionRepository,
        private GeolocatedObjectDefinitionLoader $geolocatedObjectDefinitionLoader,
        private MapDefinitionConverter $mapDefinitionConverter,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Applies no size limit: the administration upload checks MAXIMUM_FILE_SIZE_IN_BYTES itself, while the console imports a file of any size.
     */
    public function analyseFileContents(string $fileContents): MapConfigurationImportAnalysis
    {
        if ($this->startsWithByteOrderMark($fileContents)) {
            return $this->refuseFile(self::BYTE_ORDER_MARK_MESSAGE);
        }

        try {
            $decodedConfiguration = json_decode($fileContents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            return $this->refuseFile(sprintf("Le fichier n'est pas un JSON valide (%s).", $jsonException->getMessage()));
        }

        return $this->analyseDecodedConfiguration($decodedConfiguration);
    }

    public function analyseDecodedConfiguration(mixed $decodedConfiguration): MapConfigurationImportAnalysis
    {
        // Taken before the stored maps are read for the preview, so a change made while the preview is built is detected too.
        $configurationFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();
        $validationResult = $this->pivotMapConfigurationValidator->validate($decodedConfiguration);

        if ([] !== $validationResult->errors) {
            return new MapConfigurationImportAnalysis(
                errors: $validationResult->errors,
                warnings: $validationResult->warnings,
                normalizedMapConfigurations: [],
                preview: null,
                configurationFingerprint: $configurationFingerprint,
            );
        }

        return new MapConfigurationImportAnalysis(
            errors: [],
            warnings: $validationResult->warnings,
            normalizedMapConfigurations: $validationResult->acceptedMapConfigurations,
            preview: $this->buildPreview($validationResult->acceptedMapConfigurations),
            configurationFingerprint: $configurationFingerprint,
        );
    }

    /**
     * Deletes the maps through a DQL DELETE, so a base whose objects cannot be decrypted can still be replaced.
     * Any failure rolls the whole replacement back and closes the EntityManager.
     *
     * @param string|null $expectedConfigurationFingerprint the fingerprint the stored configuration must still have, null to replace whatever is stored
     *
     * @throws StaleConfigurationImportException when the stored configuration changed since that fingerprint
     * @throws DatabaseException|ORMException|KeyManagementExceptionInterface when the base cannot be written or a query parameter cannot be encrypted
     */
    public function replaceConfiguration(MapConfigurationImportAnalysis $analysis, ?string $expectedConfigurationFingerprint): void
    {
        if ($analysis->hasErrors()) {
            throw new LogicException('An import analysis with errors cannot replace the stored configuration.');
        }

        $importedAt = $this->clock->now();

        $this->entityManager->wrapInTransaction(function () use ($analysis, $expectedConfigurationFingerprint, $importedAt): void {
            if (null !== $expectedConfigurationFingerprint
                && $this->mapDefinitionRepository->computeConfigurationFingerprint() !== $expectedConfigurationFingerprint) {
                throw new StaleConfigurationImportException();
            }

            $this->mapDefinitionRepository->deleteAllMapDefinitions();
            $this->entityManager->clear();

            foreach ($analysis->normalizedMapConfigurations as $normalizedMapConfiguration) {
                $this->entityManager->persist($this->mapDefinitionConverter->toMapDefinition($normalizedMapConfiguration, $importedAt));
            }
        });
    }

    private function startsWithByteOrderMark(string $fileContents): bool
    {
        foreach (self::BYTE_ORDER_MARKS as $byteOrderMark) {
            if (str_starts_with($fileContents, $byteOrderMark)) {
                return true;
            }
        }

        return false;
    }

    private function refuseFile(string $message): MapConfigurationImportAnalysis
    {
        return new MapConfigurationImportAnalysis(
            errors: [PivotMapConfigurationValidator::formatFileMessage($message)],
            warnings: [],
            normalizedMapConfigurations: [],
            preview: null,
            configurationFingerprint: $this->mapDefinitionRepository->computeConfigurationFingerprint(),
        );
    }

    /**
     * Matches maps by exact name, since the public URL of a map is case-sensitive.
     *
     * @param list<array<string, mixed>> $normalizedMapConfigurations
     */
    private function buildPreview(array $normalizedMapConfigurations): MapConfigurationImportPreview
    {
        $storedMapsByName = $this->readStoredMapsByName();

        $addedMapNames = [];
        $modifiedMapNames = [];
        $unchangedMapNames = [];
        $notes = [];
        $importedMapNameSet = [];

        foreach ($normalizedMapConfigurations as $normalizedMapConfiguration) {
            $mapName = $normalizedMapConfiguration['mapName'];
            $importedMapNameSet[$mapName] = true;
            $storedMap = $storedMapsByName[$mapName] ?? null;

            if (null === $storedMap) {
                $addedMapNames[] = $mapName;

                continue;
            }

            // The objects that cannot be decrypted cannot be compared: the map is reported as modified rather than unchanged.
            if ([] !== $storedMap['unreadableObjectNames']) {
                $modifiedMapNames[] = $mapName;
                foreach ($storedMap['unreadableObjectNames'] as $unreadableObjectName) {
                    $notes[] = sprintf(
                        "carte « %s » : l'objet « %s » ne peut pas être déchiffré, la carte est comptée comme modifiée.",
                        $mapName,
                        $unreadableObjectName,
                    );
                }

                continue;
            }

            if ($storedMap['pivotMapConfiguration'] === $this->convertToStoredPivot($normalizedMapConfiguration)) {
                $unchangedMapNames[] = $mapName;
            } else {
                $modifiedMapNames[] = $mapName;
            }
        }

        $deletedMapNames = [];
        foreach ($storedMapsByName as $storedMap) {
            if (!isset($importedMapNameSet[$storedMap['mapName']])) {
                $deletedMapNames[] = $storedMap['mapName'];
            }
        }

        return new MapConfigurationImportPreview($addedMapNames, $modifiedMapNames, $deletedMapNames, $unchangedMapNames, $notes);
    }

    /**
     * @return array<string, array{mapName: string, pivotMapConfiguration: array<string, mixed>, unreadableObjectNames: list<string>}>
     */
    private function readStoredMapsByName(): array
    {
        $storedMapsByName = [];

        foreach ($this->mapDefinitionRepository->findAllWithTimeRules() as $storedMapDefinition) {
            $geolocatedObjectsLoadResult = $this->geolocatedObjectDefinitionLoader->loadGeolocatedObjectsOfMap($storedMapDefinition);
            $unreadableObjectNames = array_map(
                static fn(UnreadableGeolocatedObject $unreadableGeolocatedObject): string => $unreadableGeolocatedObject->name,
                $geolocatedObjectsLoadResult->unreadableGeolocatedObjects,
            );

            $storedMapsByName[$storedMapDefinition->getName()] = [
                'mapName' => $storedMapDefinition->getName(),
                'pivotMapConfiguration' => $this->mapDefinitionConverter->toPivot($storedMapDefinition, $geolocatedObjectsLoadResult->readableGeolocatedObjects),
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
