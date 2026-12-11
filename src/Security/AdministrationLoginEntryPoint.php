<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Symfony remembers the page to return to after the login for safe requests only: a POST without session
 * (a form saved after the session was lost) would land on the home page and the administrator would not
 * learn that nothing was saved. Here the page the form was on, read from the Referer, becomes the target.
 */
final readonly class AdministrationLoginEntryPoint implements AuthenticationEntryPointInterface
{
    use TargetPathTrait;

    public const string EXPIRED_SESSION_MESSAGE = 'Votre session a expiré, vos dernières modifications n\'ont pas été enregistrées.';

    private const string FIREWALL_NAME = 'admin';

    private const string ADMINISTRATION_PATH_PREFIX = '/admin/';

    private const string LOGIN_PATH = '/admin/login';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (!$request->isMethodSafe() && $request->hasSession()) {
            $session = $request->getSession();

            $pageOfOrigin = $this->findPageOfOriginFromReferer($request);
            if (null !== $pageOfOrigin) {
                $this->saveTargetPath($session, self::FIREWALL_NAME, $pageOfOrigin);
            }

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('warning', self::EXPIRED_SESSION_MESSAGE);
            }
        }

        return new RedirectResponse($this->urlGenerator->generate('admin_login', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    private function findPageOfOriginFromReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer');
        if (null === $referer) {
            return null;
        }

        if (!str_starts_with($referer, $request->getSchemeAndHttpHost().self::ADMINISTRATION_PATH_PREFIX)) {
            return null;
        }

        if (self::LOGIN_PATH === parse_url($referer, PHP_URL_PATH)) {
            return null;
        }

        return $referer;
    }
}
