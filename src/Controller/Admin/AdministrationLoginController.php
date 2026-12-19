<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ExpiredFormMessage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class AdministrationLoginController extends AbstractController
{
    #[Route('/admin/login', name: 'admin_login', methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(AuthenticationUtils $authenticationUtils): Response
    {
        // Read before the redirect of an open session, since reading it is what removes it from the session:
        // a login form of an older tab, refused once the session is open, must not show its error on a later login page.
        $authenticationError = $authenticationUtils->getLastAuthenticationError();

        if (null !== $this->getUser()) {
            return $this->redirectToRoute('admin_map_list');
        }

        return $this->render('admin/login.html.twig', [
            'errorMessage' => null === $authenticationError ? null : $this->describeAuthenticationError($authenticationError),
        ]);
    }

    /**
     * The cause of a refused password is never given.
     */
    private function describeAuthenticationError(AuthenticationException $authenticationError): string
    {
        return match (true) {
            $authenticationError instanceof TooManyLoginAttemptsAuthenticationException => 'Trop de tentatives de connexion. Réessayez dans quelques minutes.',
            // Sessions are lost when the container is recreated, which invalidates the token of an open login page.
            $authenticationError instanceof InvalidCsrfTokenException => ExpiredFormMessage::TEXT,
            default => 'Mot de passe incorrect.',
        };
    }
}
