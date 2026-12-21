<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\GeolocObjectsImportProposalStatus;

final readonly class GeolocObjectsImportProposal
{
    /**
     * @param MapConfigurationImportAnalysisResult|null $analysisResult           the tolerant analysis of GEOLOC_OBJECTS, set for Importable and NoImportableMap
     * @param string|null                               $contentFingerprint       a SHA-256 of the decoded GEOLOC_OBJECTS, set for Importable
     * @param string                                    $configurationFingerprint of the stored configuration, taken before the base was found empty
     * @param bool|null                                 $strictImportAccepts      whether app:configuration:import accepts the same value, set for Importable
     */
    public function __construct(
        public GeolocObjectsImportProposalStatus $status,
        public ?MapConfigurationImportAnalysisResult $analysisResult,
        public ?string $contentFingerprint,
        public string $configurationFingerprint,
        public ?bool $strictImportAccepts = null,
    ) {
    }
}
