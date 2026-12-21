<?php

declare(strict_types=1);

namespace App\Service;

use App\DependencyInjection\SmartJsonEnvVarProcessor;
use App\Enum\GeolocObjectsImportProposalStatus;
use App\Model\GeolocObjectsImportProposal;
use App\Repository\MapDefinitionRepository;
use App\Security\ThrowableLogDescriber;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * Tells whether the maps of GEOLOC_OBJECTS are to be proposed for import: only into an empty base, read the way json mode serves them.
 * GEOLOC_OBJECTS is read at each call, never through the container, which keeps the first value of a variable for the life of a worker:
 * a corrected mounted file is then seen at the next request by every worker. Never throws, whatever GEOLOC_OBJECTS holds.
 */
#[WithMonologChannel('configuration_backup')]
final readonly class GeolocObjectsImportProposalReader
{
    private const string GEOLOC_OBJECTS_VARIABLE_NAME = 'GEOLOC_OBJECTS';

    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapConfigurationImporter $mapConfigurationImporter,
        private SmartJsonEnvVarProcessor $smartJsonEnvVarProcessor,
        private LoggerInterface $logger,
    ) {
    }

    public function read(): GeolocObjectsImportProposal
    {
        if ($this->mapDefinitionRepository->hasAnyMapDefinition()) {
            return new GeolocObjectsImportProposal(GeolocObjectsImportProposalStatus::BaseHoldsMaps, null, null, null);
        }

        // Taken before the base is found empty a second time, so maps stored from then on make the import fail instead of being deleted.
        $configurationFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();
        if ($this->mapDefinitionRepository->hasAnyMapDefinition()) {
            return new GeolocObjectsImportProposal(GeolocObjectsImportProposalStatus::BaseHoldsMaps, null, null, null);
        }

        $decodedGeolocObjects = $this->decodeGeolocObjects();
        if (null === $decodedGeolocObjects) {
            return new GeolocObjectsImportProposal(GeolocObjectsImportProposalStatus::Unreadable, null, null, $configurationFingerprint);
        }

        if ([] === $decodedGeolocObjects) {
            return new GeolocObjectsImportProposal(GeolocObjectsImportProposalStatus::NothingToImport, null, null, $configurationFingerprint);
        }

        $tolerantAnalysisResult = $this->mapConfigurationImporter->analyseDecodedConfigurationTolerantly($decodedGeolocObjects);
        if ($tolerantAnalysisResult->hasErrors()) {
            return new GeolocObjectsImportProposal(GeolocObjectsImportProposalStatus::NoImportableMap, $tolerantAnalysisResult, null, $configurationFingerprint);
        }

        // serialize() rather than json_encode(): a number too large for a double, such as 1e999, is decoded as INF, which json_encode() refuses.
        $contentFingerprint = hash('sha256', serialize($decodedGeolocObjects));

        return new GeolocObjectsImportProposal(
            GeolocObjectsImportProposalStatus::Importable,
            $tolerantAnalysisResult,
            $contentFingerprint,
            $configurationFingerprint,
        );
    }

    public function isAcceptedByStrictImport(): bool
    {
        $decodedGeolocObjects = $this->decodeGeolocObjects();
        if (null === $decodedGeolocObjects) {
            return false;
        }

        return !$this->mapConfigurationImporter->analyseDecodedConfiguration($decodedGeolocObjects)->hasErrors();
    }

    /**
     * @return array<int|string, mixed>|null null when GEOLOC_OBJECTS cannot be read, which is logged
     */
    private function decodeGeolocObjects(): ?array
    {
        try {
            return $this->smartJsonEnvVarProcessor->getEnv(
                'smart_json',
                self::GEOLOC_OBJECTS_VARIABLE_NAME,
                self::readRawEnvironmentValue(...),
            );
        } catch (RuntimeException $exception) {
            $this->logger->error(sprintf('GEOLOC_OBJECTS cannot be read: %s', ThrowableLogDescriber::describe($exception)));

            return null;
        }
    }

    /**
     * Looks the variable up in the order of the container. A variable of the container's environment is only in $_SERVER and getenv(), since variables_order is GPCS.
     */
    private static function readRawEnvironmentValue(string $variableName): mixed
    {
        if (isset($_ENV[$variableName])) {
            return $_ENV[$variableName];
        }

        if (isset($_SERVER[$variableName])) {
            return $_SERVER[$variableName];
        }

        $processEnvironmentValue = getenv($variableName);

        return false === $processEnvironmentValue ? null : $processEnvironmentValue;
    }
}
