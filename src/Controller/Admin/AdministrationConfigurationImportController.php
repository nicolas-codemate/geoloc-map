<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PendingConfigurationPurpose;
use App\Form\ConfigurationImportType;
use App\Repository\MapDefinitionRepository;
use App\Service\MapConfigurationImporter;
use App\Service\PendingConfigurationImportSession;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationImportController extends AbstractController
{
    public function __construct(
        private readonly MapConfigurationImporter $mapConfigurationImporter,
        private readonly PendingConfigurationImportSession $pendingConfigurationImportSession,
        private readonly MapDefinitionRepository $mapDefinitionRepository,
    ) {
    }

    #[Route('/admin/configuration/import', name: 'admin_configuration_import', methods: ['POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $importForm = $this->createForm(ConfigurationImportType::class, null, [
            'action' => $this->generateUrl('admin_configuration_import'),
        ]);
        $importForm->handleRequest($request);

        if (!$importForm->isSubmitted()) {
            return $this->redirectToRoute('admin_configuration', [], Response::HTTP_SEE_OTHER);
        }

        if (!$importForm->isValid()) {
            return $this->render('admin/configuration/index.html.twig', ['importForm' => $importForm]);
        }

        $uploadedFile = $importForm->get('configurationFile')->getData();
        if (!$uploadedFile instanceof File) {
            throw new LogicException('A valid configuration import form always holds a file.');
        }

        $fileContents = $uploadedFile->getContent();
        $importAnalysisResult = $this->mapConfigurationImporter->analyseFileContents($fileContents);

        if ($importAnalysisResult->hasErrors()) {
            foreach ($importAnalysisResult->errors as $refusedFileError) {
                $importForm->get('configurationFile')->addError(new FormError($refusedFileError));
            }

            return $this->render('admin/configuration/index.html.twig', ['importForm' => $importForm], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        $this->pendingConfigurationImportSession->start(PendingConfigurationPurpose::Import, $fileContents, $this->mapDefinitionRepository->computeConfigurationFingerprint());

        return $this->redirectToRoute('admin_configuration_import_preview', [], Response::HTTP_SEE_OTHER);
    }
}
