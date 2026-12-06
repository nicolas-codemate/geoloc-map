<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationConfigurationController extends AbstractController
{
    #[Route('/admin/configuration', name: 'admin_configuration', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        return $this->render('admin/configuration/index.html.twig');
    }
}
