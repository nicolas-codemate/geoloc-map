<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Enum\PendingConfigurationPurpose;
use App\Exception\StaleConfigurationImportException;
use App\Form\ExpiredFormMessage;
use App\Security\ThrowableLogDescriber;
use App\Service\ConfigurationBackupRecorder;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\Exception\ORMException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationImportConfirmController extends AbstractController
{
    use DiscardsPendingConfigurationImportTrait;
    use RecordsConfigurationBackupAfterSaveTrait;

    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly LoggerInterface $logger,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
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
            return $this->discardPendingImportAndRedirect(self::NO_PENDING_IMPORT_MESSAGE);
        }

        if ($payload->getString('pendingImportId') !== $pendingImport->id) {
            $this->addFlash('error', 'Un autre fichier a été déposé depuis cet aperçu : vérifiez le nouvel aperçu.');

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($pendingImport->fileContents);
        if ($importAnalysis->hasErrors()) {
            return $this->discardPendingImportAndRedirect(self::REFUSED_PENDING_IMPORT_MESSAGE);
        }

        // After a failure the EntityManager is closed: answer with a redirect only, so the next request gets a new one.
        try {
            $this->mapConfigurationImporter->replaceConfiguration($importAnalysis, $pendingImport->configurationFingerprint);
        } catch (StaleConfigurationImportException) {
            return $this->discardPendingImportAndRedirect("La configuration a changé depuis l'aperçu : déposez à nouveau le fichier.");
        } catch (DatabaseException|ORMException|KeyManagementExceptionInterface $exception) {
            $this->logger->error(sprintf('Configuration import failed, nothing was replaced: %s', ThrowableLogDescriber::describe($exception)));
            $this->addFlash('error', "L'import a échoué : aucune modification n'a été enregistrée.");

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $this->pendingConfigurationImportSession->discard(PendingConfigurationPurpose::Import);
        $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Import);
        $this->addFlash('success', sprintf(
            'La configuration importée a remplacé la configuration précédente : %d carte(s).',
            count($importAnalysis->normalizedMapConfigurations),
        ));

        return $this->redirectToRoute('admin_home', [], Response::HTTP_SEE_OTHER);
    }
}
