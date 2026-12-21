<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs after the session listener (-1000), which rewrites Cache-Control on responses that use the session.
 * A response that already sends no Referer at all keeps that stricter policy.
 */
#[AsEventListener(KernelEvents::RESPONSE, priority: -1024)]
final readonly class AdministrationSecurityHeadersListener
{
    public const string NO_REFERRER_POLICY = 'no-referrer';

    private const array SECURITY_HEADERS = [
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "frame-ancestors 'none'",
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
        'X-Robots-Tag' => 'noindex',
    ];

    public function __construct(
        private Security $security,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if ('admin' !== $this->security->getFirewallConfig($event->getRequest())?->getName()) {
            return;
        }

        $responseHeaders = $event->getResponse()->headers;
        $responseSendsNoReferrer = self::NO_REFERRER_POLICY === $responseHeaders->get('Referrer-Policy');

        foreach (self::SECURITY_HEADERS as $headerName => $headerValue) {
            $responseHeaders->set($headerName, $headerValue);
        }

        if ($responseSendsNoReferrer) {
            $responseHeaders->set('Referrer-Policy', self::NO_REFERRER_POLICY);
        }
    }
}
