<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\GeolocObjectsImportProposalStatus;
use LogicException;

final readonly class GeolocObjectsImportProposal
{
    /**
     * @param MapConfigurationImportAnalysisResult|null $analysisResult           the tolerant analysis of GEOLOC_OBJECTS
     * @param string|null                               $contentFingerprint       a SHA-256 of the decoded GEOLOC_OBJECTS
     * @param string|null                               $configurationFingerprint of the stored configuration, taken before the base was found empty
     */
    public function __construct(
        public GeolocObjectsImportProposalStatus $status,
        public ?MapConfigurationImportAnalysisResult $analysisResult,
        public ?string $contentFingerprint,
        public ?string $configurationFingerprint,
    ) {
    }

    public function getAnalysisResult(): MapConfigurationImportAnalysisResult
    {
        return match ($this->status) {
            GeolocObjectsImportProposalStatus::NoImportableMap,
            GeolocObjectsImportProposalStatus::Importable => $this->analysisResult,
            GeolocObjectsImportProposalStatus::BaseHoldsMaps,
            GeolocObjectsImportProposalStatus::NothingToImport,
            GeolocObjectsImportProposalStatus::Unreadable => null,
        } ?? throw $this->createAbsentValueException('analysis result');
    }

    public function getContentFingerprint(): string
    {
        return match ($this->status) {
            GeolocObjectsImportProposalStatus::Importable => $this->contentFingerprint,
            GeolocObjectsImportProposalStatus::BaseHoldsMaps,
            GeolocObjectsImportProposalStatus::NothingToImport,
            GeolocObjectsImportProposalStatus::Unreadable,
            GeolocObjectsImportProposalStatus::NoImportableMap => null,
        } ?? throw $this->createAbsentValueException('content fingerprint');
    }

    public function getConfigurationFingerprint(): string
    {
        return match ($this->status) {
            GeolocObjectsImportProposalStatus::NothingToImport,
            GeolocObjectsImportProposalStatus::Unreadable,
            GeolocObjectsImportProposalStatus::NoImportableMap,
            GeolocObjectsImportProposalStatus::Importable => $this->configurationFingerprint,
            GeolocObjectsImportProposalStatus::BaseHoldsMaps => null,
        } ?? throw $this->createAbsentValueException('configuration fingerprint');
    }

    private function createAbsentValueException(string $valueDescription): LogicException
    {
        return new LogicException(sprintf('A GEOLOC_OBJECTS proposal with the status %s has no %s.', $this->status->name, $valueDescription));
    }
}
