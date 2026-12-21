<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationReplacementStatus;
use App\Enum\GeolocObjectsImportProposalStatus;
use App\Model\ConfigurationReplacementResult;
use App\Model\GeolocObjectsImportProposal;
use App\Service\ConfigurationReplacer;
use App\Service\GeolocObjectsImportPreviewSession;
use App\Service\GeolocObjectsImportProposalReader;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocObjectsImportConfirmController extends AbstractController
{
    use NamesThePreviousStateBackupTrait;
    use RedirectsExpiredFormTrait;
    use WarnsWhenConfigurationBackupFailedTrait;

    public const string NO_PREVIEWED_IMPORT_MESSAGE = "Aucun aperçu de l'import de GEOLOC_OBJECTS : vérifiez cet aperçu avant d'importer.";

    public const string GEOLOC_OBJECTS_CHANGED_MESSAGE = "GEOLOC_OBJECTS a changé depuis l'aperçu : rien n'a été importé. Vérifiez le nouvel aperçu.";

    public const string CONFIGURATION_CHANGED_MESSAGE = "La configuration a changé depuis l'aperçu : rien n'a été importé.";

    public function __construct(
        private readonly GeolocObjectsImportProposalReader $geolocObjectsImportProposalReader,
        private readonly GeolocObjectsImportPreviewSession $geolocObjectsImportPreviewSession,
        private readonly ConfigurationReplacer $configurationReplacer,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/configuration/geoloc-objects/confirm', name: 'admin_geoloc_objects_import_confirm', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('confirm-geoloc-objects-import', $request->getPayload()->getString('_token'))) {
            return $this->redirectToRouteWithExpiredFormMessage('admin_geoloc_objects_import_preview');
        }

        $previewedFingerprints = $this->geolocObjectsImportPreviewSession->findPreviewedFingerprints();
        if (null === $previewedFingerprints) {
            return $this->redirectWithError('admin_geoloc_objects_import_preview', self::NO_PREVIEWED_IMPORT_MESSAGE);
        }

        $proposal = $this->geolocObjectsImportProposalReader->read();

        return match ($proposal->status) {
            GeolocObjectsImportProposalStatus::BaseHoldsMaps => $this->forgetPreviewAndRedirectWithError('admin_map_list', self::CONFIGURATION_CHANGED_MESSAGE),
            GeolocObjectsImportProposalStatus::NothingToImport,
            GeolocObjectsImportProposalStatus::Unreadable,
            GeolocObjectsImportProposalStatus::NoImportableMap => $this->forgetPreviewAndRedirectWithError('admin_geoloc_objects_import_preview', self::GEOLOC_OBJECTS_CHANGED_MESSAGE),
            GeolocObjectsImportProposalStatus::Importable => $this->importWhenUnchangedSinceThePreview(
                $proposal,
                $previewedFingerprints['contentFingerprint'],
                $previewedFingerprints['configurationFingerprint'],
            ),
        };
    }

    private function importWhenUnchangedSinceThePreview(
        GeolocObjectsImportProposal $proposal,
        string $previewedContentFingerprint,
        string $previewedConfigurationFingerprint,
    ): Response {
        if ($proposal->contentFingerprint !== $previewedContentFingerprint) {
            return $this->forgetPreviewAndRedirectWithError('admin_geoloc_objects_import_preview', self::GEOLOC_OBJECTS_CHANGED_MESSAGE);
        }

        $tolerantAnalysisResult = $proposal->analysisResult
            ?? throw new LogicException('An importable GEOLOC_OBJECTS proposal always holds its analysis.');

        $replacementResult = $this->configurationReplacer->importGeolocObjects($tolerantAnalysisResult, $previewedConfigurationFingerprint);

        return match ($replacementResult->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulImport($replacementResult),
            ConfigurationReplacementStatus::ConfigurationChanged => $this->forgetPreviewAndRedirectWithError('admin_map_list', self::CONFIGURATION_CHANGED_MESSAGE),
            ConfigurationReplacementStatus::StorageFailed => $this->redirectWithError('admin_geoloc_objects_import_preview', "L'import a échoué : aucune modification n'a été enregistrée."),
            ConfigurationReplacementStatus::RefusedByValidation => throw new LogicException('An importable GEOLOC_OBJECTS proposal has no error.'),
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration,
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => throw new LogicException('An import is never refused because of its before-import backup.'),
        };
    }

    private function redirectAfterSuccessfulImport(ConfigurationReplacementResult $replacementResult): Response
    {
        $this->geolocObjectsImportPreviewSession->forget();

        // The preview is gone once the base holds maps: each deviation stays visible after the import, to be corrected in the administration.
        foreach ($replacementResult->analysisResult->warnings as $analysisWarning) {
            $this->addFlash('warning', sprintf('Avertissement : %s', $analysisWarning));
        }

        $importedMapCount = count($replacementResult->analysisResult->normalizedMapConfigurations);
        $this->addFlashesNamingThePreviousState(
            sprintf('GEOLOC_OBJECTS a été importé : %d %s.', $importedMapCount, $importedMapCount > 1 ? 'cartes' : 'carte'),
            $replacementResult->getBeforeReplacementRecordingResult(),
        );
        $this->warnWhenConfigurationBackupFailed($replacementResult->getAfterReplacementRecordingResult());

        return $this->redirectToRoute('admin_map_list', [], Response::HTTP_SEE_OTHER);
    }

    private function forgetPreviewAndRedirectWithError(string $route, string $errorMessage): Response
    {
        $this->geolocObjectsImportPreviewSession->forget();

        return $this->redirectWithError($route, $errorMessage);
    }

    private function redirectWithError(string $route, string $errorMessage): Response
    {
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute($route, [], Response::HTTP_SEE_OTHER);
    }
}
