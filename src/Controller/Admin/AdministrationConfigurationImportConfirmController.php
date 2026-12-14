<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationReplacementStatus;
use App\Enum\PendingConfigurationPurpose;
use App\Form\ExpiredFormMessage;
use App\Service\ConfigurationReplacementOutcome;
use App\Service\ConfigurationReplacer;
use App\Service\PendingConfigurationImportSession;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationImportConfirmController extends AbstractController
{
    use DiscardsPendingConfigurationTrait;
    use NamesThePreviousStateBackupTrait;
    use WarnsWhenConfigurationBackupFailedTrait;

    private const string CONFIGURATION_CHANGED_SINCE_PREVIEW_MESSAGE = "La configuration a changé depuis l'aperçu : déposez à nouveau le fichier.";

    public function __construct(
        private readonly ConfigurationReplacer $configurationReplacer,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/configuration/import/confirm', name: 'admin_configuration_import_confirm', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('confirm-configuration-import', $payload->getString('_token'))) {
            $this->addFlash('error', ExpiredFormMessage::TEXT);

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $pendingImport = $this->pendingConfigurationImportSession->findReadable(PendingConfigurationPurpose::Import);
        if (null === $pendingImport) {
            return $this->discardMissingPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import);
        }

        if ($payload->getString('pendingImportId') !== $pendingImport->id) {
            $this->addFlash('error', 'Un autre fichier a été déposé depuis cet aperçu : vérifiez le nouvel aperçu.');

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $replacementOutcome = $this->configurationReplacer->import($pendingImport->fileContents, $pendingImport->configurationFingerprint);

        return match ($replacementOutcome->status) {
            ConfigurationReplacementStatus::Replaced => $this->redirectAfterSuccessfulImport($replacementOutcome),
            ConfigurationReplacementStatus::RefusedByValidation => $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import, self::REFUSED_PENDING_FILE_MESSAGE),
            ConfigurationReplacementStatus::ConfigurationChanged => $this->discardPendingConfigurationAndRedirect(PendingConfigurationPurpose::Import, self::CONFIGURATION_CHANGED_SINCE_PREVIEW_MESSAGE),
            ConfigurationReplacementStatus::StorageFailed => $this->redirectToPreviewAfterFailedImport(),
            ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration,
            ConfigurationReplacementStatus::BeforeReplacementBackupFailed => throw new LogicException('An import is never refused because of its before-import backup.'),
        };
    }

    private function redirectAfterSuccessfulImport(ConfigurationReplacementOutcome $replacementOutcome): Response
    {
        $beforeReplacementRecording = $replacementOutcome->beforeReplacementRecording
            ?? throw new LogicException('An imported configuration always has its before-import recording.');
        $afterReplacementRecording = $replacementOutcome->afterReplacementRecording
            ?? throw new LogicException('An imported configuration always has its after-import recording.');

        $importedMapCount = count($replacementOutcome->analysis->normalizedMapConfigurations);

        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Import);
        $this->addFlashesNamingThePreviousState(
            sprintf(
                'La configuration importée a remplacé la configuration précédente : %d %s.',
                $importedMapCount,
                $importedMapCount > 1 ? 'cartes' : 'carte',
            ),
            $beforeReplacementRecording,
        );
        $this->warnWhenConfigurationBackupFailed($afterReplacementRecording);

        return $this->redirectToRoute('admin_home', [], Response::HTTP_SEE_OTHER);
    }

    private function redirectToPreviewAfterFailedImport(): Response
    {
        $this->addFlash('error', "L'import a échoué : aucune modification n'a été enregistrée.");

        return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
    }
}
