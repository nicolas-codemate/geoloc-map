<?php

declare(strict_types=1);

namespace App\Security;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Runs after the gate (48), so a disabled administration still answers 404 over HTTP, and before the router (32)
 * and the firewall (8): a refused request starts no session and costs no login attempt.
 */
#[AsEventListener(KernelEvents::REQUEST, priority: 40)]
#[WithMonologChannel('admin_authentication')]
final readonly class AdministrationHttpsRequirementListener
{
    public function __construct(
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
