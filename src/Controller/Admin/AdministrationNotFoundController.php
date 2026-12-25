<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationNotFoundController extends AbstractController
{
    /**
     * Matching every path under /admin lets the access control redirect anonymous visitors to the login page
     * first: only an authenticated administrator gets the 404.
     */
    #[Route('/admin/{path}', name: 'admin_not_found', requirements: ['path' => '.*'], defaults: ['path' => ''], priority: -10)]
    public function __invoke(): Response
    {
        throw $this->createNotFoundException();
    }
}
