<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationHomeController extends AbstractController
{
    #[Route('/admin', name: 'admin_home', priority: 1)]
    public function __invoke(): Response
    {
        return $this->render('admin/home.html.twig');
    }
}
