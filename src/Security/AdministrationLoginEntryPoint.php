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
 * A background GET (the refresh of the source states) is remembered by Symfony too: it is forgotten here,
 * otherwise the next login would land on a bare fragment.
 */
final readonly class AdministrationLoginEntryPoint implements AuthenticationEntryPointInterface
{
    use TargetPathTrait;

    public const string EXPIRED_SESSION_MESSAGE = 'Votre session a expiré, vos dernières modifications n\'ont pas été enregistrées.';

    private const string FIREWALL_NAME = 'admin';

    private const string ADMINISTRATION_PATH_PREFIX = '/admin/';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if ($request->isMethodSafe() && $request->hasSession() && !$this->asksForAPage($request)) {
            $this->forgetBackgroundRequestAsPageToReturnTo($request);
        }

        if (!$request->isMethodSafe() && $request->hasSession() && $this->asksForAPage($request)) {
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

    private function forgetBackgroundRequestAsPageToReturnTo(Request $request): void
    {
        $session = $request->getSession();
        if ($this->getTargetPath($session, self::FIREWALL_NAME) === $request->getUri()) {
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
