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
 * A logout sends nothing to save and is no page to return to: the login that follows leads to the maps.
 */
final readonly class AdministrationLoginEntryPoint implements AuthenticationEntryPointInterface
{
    use TargetPathTrait;

    public const string EXPIRED_SESSION_MESSAGE = 'Votre session a expiré, vos dernières modifications n\'ont pas été enregistrées.';

    private const string FIREWALL_NAME = 'admin';

    private const string ADMINISTRATION_PATH_PREFIX = '/admin/';

    private const string LOGOUT_ROUTE_NAME = '_logout_admin';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if ($this->isLogout($request)) {
            $this->forgetPageToReturnTo($request);
        } elseif (!$request->isMethodSafe() && $request->hasSession() && $this->asksForAPage($request)) {
            $session = $request->getSession();

            $pageOfOrigin = $this->findPageOfOriginFromReferer($request);
            if (null !== $pageOfOrigin) {
                $this->saveTargetPath($session, self::FIREWALL_NAME, $pageOfOrigin);
            }

            if ($session instanceof FlashBagAwareSessionInterface) {
                $this->addExpiredSessionMessageOnce($session);
            }
        }

        return new RedirectResponse($this->urlGenerator->generate('admin_login', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    /**
     * A form sent by the browser or by Turbo names text/html; a background request (the source test) accepts anything and shows no page.
     */
    private function asksForAPage(Request $request): bool
    {
        return in_array('text/html', $request->getAcceptableContentTypes(), true);
    }

    private function isLogout(Request $request): bool
    {
        return self::LOGOUT_ROUTE_NAME === $request->attributes->get('_route');
    }

    /**
     * Symfony saves a refused GET of the logout path as the page to return to, and the login would lead to a refused logout.
     * A session the request did not bring is not started: its new cookie would replace the one of an administrator logged in
     * elsewhere when another site sends the request.
     */
    private function forgetPageToReturnTo(Request $request): void
    {
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session->isStarted() || $request->hasPreviousSession()) {
            $this->removeTargetPath($session, self::FIREWALL_NAME);
        }
    }

    private function addExpiredSessionMessageOnce(FlashBagAwareSessionInterface $session): void
    {
        $flashBag = $session->getFlashBag();
        if (in_array(self::EXPIRED_SESSION_MESSAGE, $flashBag->peek('warning'), true)) {
            return;
        }

        $flashBag->add('warning', self::EXPIRED_SESSION_MESSAGE);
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

        if ($this->urlGenerator->generate('admin_login') === parse_url($referer, PHP_URL_PATH)) {
            return null;
        }

        return $referer;
    }
}
