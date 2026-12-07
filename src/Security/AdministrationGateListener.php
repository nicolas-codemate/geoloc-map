<?php

declare(strict_types=1);

namespace App\Security;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Runs before the router (32) and the firewall (8): a disabled administration answers 404, not a redirect to the login page,
 * and a request over HTTP is refused before any session starts and without costing a login attempt.
 */
#[AsEventListener(KernelEvents::REQUEST, priority: 48)]
#[WithMonologChannel('admin_authentication')]
final readonly class AdministrationGateListener
{
    public function __construct(
        private AdministrationAvailability $administrationAvailability,
        private Security $security,
        private Environment $twig,
        private LoggerInterface $logger,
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

        if (!$this->administrationAvailability->isEnabled()) {
            throw new NotFoundHttpException();
        }

        if ($request->isSecure()) {
            return;
        }

        $this->logger->warning('Administration: a request over HTTP was refused. Serve the application over HTTPS; behind a reverse proxy that handles HTTPS, set TRUSTED_PROXIES.');

        $event->setResponse(new Response(
            $this->twig->render('admin/https_required.html.twig'),
            Response::HTTP_FORBIDDEN,
        ));
    }
}
