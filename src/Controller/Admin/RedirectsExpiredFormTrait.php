<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ExpiredFormMessage;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that sends back to a page, with the expired-form message, a request whose CSRF token is refused.
 */
trait RedirectsExpiredFormTrait
{
    /**
     * @param array<string, mixed> $parameters
     */
    private function redirectToRouteWithExpiredFormMessage(string $route, array $parameters = []): RedirectResponse
    {
        $this->addFlash('error', ExpiredFormMessage::TEXT);

        return $this->redirectToRoute($route, $parameters, Response::HTTP_SEE_OTHER);
    }
}
