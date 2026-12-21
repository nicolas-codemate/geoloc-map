<?php

declare(strict_types=1);

namespace App\Security;

use App\Enum\ConfigurationStorageMode;
use App\Model\AdministrationSetupAddress;
use App\Service\AdministrationSetup;
use App\Service\AdministrationSetupToken;
use App\Service\ConfiguredStorageMode;
use Closure;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Runs before the router (32) and the firewall (8): a disabled administration answers 404, not a redirect to the login page,
 * and a request over HTTP is refused before any session starts and without costing a login attempt.
 * The setup page is the only /admin path open while the administration is disabled, and only to the holder of the token
 * printed at start: the token is turned into a session proof here, so the router and the access log after it never see it.
 */
#[AsEventListener(KernelEvents::REQUEST, priority: 48)]
#[WithMonologChannel('admin_authentication')]
final readonly class AdministrationGateListener
{
    /**
     * @param Closure(): AdministrationSetup $administrationSetupProvider
     */
    public function __construct(
        private AdministrationAvailability $administrationAvailability,
        private ConfiguredStorageMode $configuredStorageMode,
        private AdministrationSetupToken $administrationSetupToken,
        private AdministrationSetupSession $administrationSetupSession,
        private UrlGeneratorInterface $urlGenerator,
        private Security $security,
        private Environment $twig,
        private LoggerInterface $logger,
        #[AutowireServiceClosure(AdministrationSetup::class)]
        private Closure $administrationSetupProvider,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if ('admin' !== $this->security->getFirewallConfig($request)?->getName()) {
            return;
        }

        if (AdministrationSetupAddress::PATH === rawurldecode($request->getPathInfo())) {
            $this->guardSetupPage($event, $request);

            return;
        }

        if (!$this->administrationAvailability->isEnabled()) {
            throw new NotFoundHttpException();
        }

        if ($request->isSecure()) {
            return;
        }

        $this->logger->warning('Administration: a request over HTTP was refused. Serve the application over HTTPS; behind a reverse proxy that handles HTTPS, set TRUSTED_PROXIES.');

        $event->setResponse($this->renderForbiddenPage('admin/https_required.html.twig'));
    }

    /**
     * 404 unless the setup is open and the token is presented, then 403 over HTTP: an unknown visitor cannot tell
     * the setup page from any other missing page.
     */
    private function guardSetupPage(RequestEvent $event, Request $request): void
    {
        $storageModeHasSetup = match ($this->configuredStorageMode->resolve()) {
            ConfigurationStorageMode::Json => false,
            ConfigurationStorageMode::Database => true,
        };
        if (!$storageModeHasSetup) {
            throw new NotFoundHttpException();
        }

        if (($this->administrationSetupProvider)()->requirements()->isClosed()) {
            $this->sendSetupProofHolderToLoginPage($event, $request);

            return;
        }

        if (!$request->isSecure()) {
            $this->refuseSetupPageOverHttp($event, $request);

            return;
        }

        $queryToken = self::findQueryToken($request);
        if (null !== $queryToken && $this->administrationSetupToken->isValid($queryToken)) {
            $this->turnQueryTokenIntoSessionProof($event);

            return;
        }

        $currentTokenHash = $this->administrationSetupToken->currentTokenHash();
        if (null === $currentTokenHash || !$this->administrationSetupSession->holdsProofOf($request, $currentTokenHash)) {
            throw new NotFoundHttpException();
        }
    }

    /**
     * The setup was completed elsewhere while this browser still showed the form: its administrator must learn
     * whether the key it shows was saved.
     */
    private function sendSetupProofHolderToLoginPage(RequestEvent $event, Request $request): void
    {
        $isSetupProofHolder = $request->isSecure() && $this->administrationSetupSession->holdsProof($request);
        if (!$isSetupProofHolder) {
            throw new NotFoundHttpException();
        }

        $generatedEncodedEncryptionKey = $this->administrationSetupSession->findPendingSetup()?->generatedEncodedEncryptionKey;
        $this->administrationSetupSession->clear();

        $warningMessage = 'La configuration a été terminée ailleurs, par exemple dans un autre navigateur.';
        if (null !== $generatedEncodedEncryptionKey && !($this->administrationSetupProvider)()->isEncryptionKeyInUse($generatedEncodedEncryptionKey)) {
            $warningMessage .= ' La clé de chiffrement affichée dans ce navigateur n\'a pas été enregistrée : ne l\'utilisez pas.';
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $warningMessage);
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('admin_login'), Response::HTTP_SEE_OTHER));
    }

    /**
     * A valid token sent over HTTP travelled in clear: it is disabled. The session is never read over HTTP.
     */
    private function refuseSetupPageOverHttp(RequestEvent $event, Request $request): void
    {
        $queryToken = self::findQueryToken($request);
        if (null === $queryToken || !$this->administrationSetupToken->isValid($queryToken)) {
            throw new NotFoundHttpException();
        }

        try {
            $this->administrationSetupToken->delete();
            $this->logger->warning('Administration setup: the setup address was opened over HTTP, so it is disabled. Serve the application over HTTPS; behind a reverse proxy that handles HTTPS, set TRUSTED_PROXIES. Then restart the container to print a new setup address.');
        } catch (IOException) {
            $this->logger->error('Administration setup: the setup address was opened over HTTP, but its token file cannot be deleted. Serve the application over HTTPS; behind a reverse proxy that handles HTTPS, set TRUSTED_PROXIES. Then restart the container to print a new setup address.');
        }

        // The address of this page holds the token: its styles, scripts and icon must not receive it in a Referer.
        $addressDisabledResponse = $this->renderForbiddenPage('admin/setup/address_disabled.html.twig');
        $addressDisabledResponse->headers->set('Referrer-Policy', AdministrationSecurityHeadersListener::NO_REFERRER_POLICY);
        $event->setResponse($addressDisabledResponse);
    }

    private function turnQueryTokenIntoSessionProof(RequestEvent $event): void
    {
        $currentTokenHash = $this->administrationSetupToken->currentTokenHash();
        if (null === $currentTokenHash) {
            throw new NotFoundHttpException();
        }

        $proofCookie = $this->administrationSetupSession->storeProof($currentTokenHash);

        $redirectResponse = new RedirectResponse($this->urlGenerator->generate('admin_setup'), Response::HTTP_SEE_OTHER);
        $redirectResponse->headers->setCookie($proofCookie);
        $event->setResponse($redirectResponse);
    }

    private function renderForbiddenPage(string $templateName): Response
    {
        return new Response($this->twig->render($templateName), Response::HTTP_FORBIDDEN);
    }

    /**
     * Returns null when the parameter is missing or is not a string, such as "?token[]=...".
     */
    private static function findQueryToken(Request $request): ?string
    {
        $queryToken = $request->query->all()[AdministrationSetupAddress::TOKEN_QUERY_PARAMETER] ?? null;
        if (!is_string($queryToken) || '' === $queryToken) {
            return null;
        }

        return $queryToken;
    }
}
