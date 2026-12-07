<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ConfigurationImportType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationController extends AbstractController
{
    #[Route('/admin/configuration', name: 'admin_configuration', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $importForm = $this->createForm(ConfigurationImportType::class, null, [
            'action' => $this->generateUrl('admin_configuration_import'),
        ]);

        return $this->render('admin/configuration/index.html.twig', [
            'importForm' => $importForm,
            'refusedFileErrors' => [],
        ]);
    }
}
