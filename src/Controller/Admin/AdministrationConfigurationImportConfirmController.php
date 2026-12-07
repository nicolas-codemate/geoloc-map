<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\StaleConfigurationImportException;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use App\Service\PendingConfigurationImportStore;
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
    private const string NO_PENDING_IMPORT_MESSAGE = 'Aucun import en attente : déposez à nouveau le fichier.';

    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly PendingConfigurationImportStore $pendingConfigurationImportStore,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/admin/configuration/import/confirm', name: 'admin_configuration_import_confirm', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('confirm-configuration-import', $payload->getString('_token'))) {
            $this->addFlash('error', "L'import a été refusé : le formulaire a expiré. Recommencez.");

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $pendingImport = $this->pendingConfigurationImportSession->find();
        if (null === $pendingImport) {
            return $this->discardPendingImportAndRedirect(self::NO_PENDING_IMPORT_MESSAGE);
        }

        if ($payload->getString('pendingImportId') !== $pendingImport['id']) {
            $this->addFlash('error', 'Un autre fichier a été déposé depuis cet aperçu : vérifiez le nouvel aperçu.');

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $pendingFileContents = $this->pendingConfigurationImportStore->read($pendingImport['id']);
        if (null === $pendingFileContents) {
            return $this->discardPendingImportAndRedirect(self::NO_PENDING_IMPORT_MESSAGE);
        }

        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($pendingFileContents);
        if ($importAnalysis->hasErrors()) {
            return $this->discardPendingImportAndRedirect('Le fichier en attente a été refusé : déposez-le à nouveau pour voir les erreurs.');
        }

        // After a failure the EntityManager is closed: answer with a redirect only, so the next request gets a new one.
        try {
            $this->mapConfigurationImporter->replaceConfiguration($importAnalysis, $pendingImport['fingerprint']);
        } catch (StaleConfigurationImportException) {
            return $this->discardPendingImportAndRedirect("La configuration a changé depuis l'aperçu : déposez à nouveau le fichier.");
        } catch (DatabaseException|ORMException|KeyManagementExceptionInterface $exception) {
            $this->logger->error(sprintf('Configuration import failed, nothing was replaced: %s: %s', $exception::class, $exception->getMessage()));
            $this->addFlash('error', "L'import a échoué : aucune modification n'a été enregistrée.");

            return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
        }

        $this->pendingConfigurationImportSession->discard();
        $this->addFlash('success', sprintf(
            'La configuration importée a remplacé la configuration précédente : %d carte(s).',
            count($importAnalysis->normalizedMapConfigurations),
        ));

        return $this->redirectToRoute('admin_home', [], Response::HTTP_SEE_OTHER);
    }

    private function discardPendingImportAndRedirect(string $errorMessage): Response
    {
        $this->pendingConfigurationImportSession->discard();
        $this->addFlash('error', $errorMessage);

        return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
    }
}
