<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Model\AdministrationSetupAddress;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * AdministrationGateListener lets a request through only while the setup is open and the session holds the proof of its token.
 */
class AdministrationSetupController extends AbstractController
{
    #[Route(AdministrationSetupAddress::PATH, name: 'admin_setup', methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(): Response
    {
        return $this->render('admin/setup/setup.html.twig');
    }
}
