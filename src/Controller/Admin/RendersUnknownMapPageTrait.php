<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Component\HttpFoundation\Response;

trait RendersUnknownMapPageTrait
{
    private function renderUnknownMapPage(): Response
    {
        return $this->render('admin/map/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
    }
}
