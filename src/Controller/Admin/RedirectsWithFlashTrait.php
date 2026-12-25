<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that answers a form with a message on the page it sends back to.
 */
trait RedirectsWithFlashTrait
{
    /**
     * @param string               $flashType  success, info, warning or error
     * @param array<string, mixed> $parameters
     */
    private function redirectWithFlash(string $flashType, string $flashMessage, string $route, array $parameters = []): RedirectResponse
    {
        $this->addFlash($flashType, $flashMessage);

        return $this->redirectToRoute($route, $parameters, Response::HTTP_SEE_OTHER);
    }
}
