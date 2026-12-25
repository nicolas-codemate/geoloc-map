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
        return $this->analysisResult ?? throw $this->createAbsentValueException('analysis result');
    }

    public function getContentFingerprint(): string
    {
        return $this->contentFingerprint ?? throw $this->createAbsentValueException('content fingerprint');
    }

    public function getConfigurationFingerprint(): string
    {
        return $this->configurationFingerprint ?? throw $this->createAbsentValueException('configuration fingerprint');
    }

    private function createAbsentValueException(string $valueDescription): LogicException
    {
        return new LogicException(sprintf('A GEOLOC_OBJECTS proposal with the status %s has no %s.', $this->status->name, $valueDescription));
    }
}
