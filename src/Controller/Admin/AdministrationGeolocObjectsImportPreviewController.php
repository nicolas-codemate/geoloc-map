<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\GeolocObjectsImportProposalStatus;
use App\Model\GeolocObjectsImportProposal;
use App\Model\MapConfigurationImportAnalysisResult;
use App\Service\GeolocObjectsImportPreviewSession;
use App\Service\GeolocObjectsImportProposalReader;
use App\Service\MapConfigurationImporter;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocObjectsImportPreviewController extends AbstractController
{
    public const string BASE_HOLDS_MAPS_MESSAGE = "La base contient déjà des cartes : l'import de GEOLOC_OBJECTS n'est proposé que pour une base vide.";

    private const string NOTHING_TO_IMPORT_MESSAGE = 'GEOLOC_OBJECTS ne contient aucune carte : rien à importer.';

    public function __construct(
        private readonly GeolocObjectsImportProposalReader $geolocObjectsImportProposalReader,
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly GeolocObjectsImportPreviewSession $geolocObjectsImportPreviewSession,
    ) {
    }

    #[Route('/admin/configuration/geoloc-objects', name: 'admin_geoloc_objects_import_preview', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $proposal = $this->geolocObjectsImportProposalReader->read();

        return match ($proposal->status) {
            GeolocObjectsImportProposalStatus::BaseHoldsMaps => $this->redirectToTheMapListWithFlash('error', self::BASE_HOLDS_MAPS_MESSAGE),
            GeolocObjectsImportProposalStatus::NothingToImport => $this->redirectToTheMapListWithFlash('info', self::NOTHING_TO_IMPORT_MESSAGE),
            // The map list explains why GEOLOC_OBJECTS cannot be read and what to do.
            GeolocObjectsImportProposalStatus::Unreadable => $this->redirectToRoute('admin_map_list', [], Response::HTTP_SEE_OTHER),
            GeolocObjectsImportProposalStatus::NoImportableMap => $this->renderNoImportableMap($this->getAnalysisResult($proposal)),
            GeolocObjectsImportProposalStatus::Importable => $this->renderImportablePreview($proposal, $this->getAnalysisResult($proposal)),
        };
    }

    private function renderImportablePreview(GeolocObjectsImportProposal $proposal, MapConfigurationImportAnalysisResult $tolerantAnalysisResult): Response
    {
        $contentFingerprint = $proposal->contentFingerprint
            ?? throw new LogicException('An importable GEOLOC_OBJECTS proposal always holds its content fingerprint.');

        $importPreview = $this->mapConfigurationImporter->buildPreview($tolerantAnalysisResult);

        // A map stored since the proposal was read: the base is no longer empty, so nothing is proposed any more.
        if ($importPreview->configurationFingerprint !== $proposal->configurationFingerprint) {
            return $this->redirectToTheMapListWithFlash('error', self::BASE_HOLDS_MAPS_MESSAGE);
        }

        $this->geolocObjectsImportPreviewSession->remember($contentFingerprint, $proposal->configurationFingerprint);

        return $this->render('admin/configuration/geoloc_objects_preview.html.twig', [
            'importedMapCount' => count($tolerantAnalysisResult->normalizedMapConfigurations),
            'importErrors' => [],
            'importWarnings' => $tolerantAnalysisResult->warnings,
            'importPreview' => $importPreview,
        ]);
    }

    private function renderNoImportableMap(MapConfigurationImportAnalysisResult $tolerantAnalysisResult): Response
    {
        $this->geolocObjectsImportPreviewSession->forget();

        return $this->render('admin/configuration/geoloc_objects_preview.html.twig', [
            'importedMapCount' => 0,
            'importErrors' => $tolerantAnalysisResult->errors,
            'importWarnings' => $tolerantAnalysisResult->warnings,
            'importPreview' => null,
        ]);
    }

    private function getAnalysisResult(GeolocObjectsImportProposal $proposal): MapConfigurationImportAnalysisResult
    {
        return $proposal->analysisResult
            ?? throw new LogicException(sprintf('A GEOLOC_OBJECTS proposal with the status %s always holds its analysis.', $proposal->status->name));
    }

    private function redirectToTheMapListWithFlash(string $flashType, string $flashMessage): Response
    {
        $this->addFlash($flashType, $flashMessage);

        return $this->redirectToRoute('admin_map_list', [], Response::HTTP_SEE_OTHER);
    }
}
