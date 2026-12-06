<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs before the router (32) and the firewall (8): a disabled administration answers 404, not a redirect to the login page.
 */
#[AsEventListener(KernelEvents::REQUEST, priority: 48)]
final readonly class AdministrationGateListener
{
    public function __construct(
        private AdministrationAvailability $administrationAvailability,
        private Security $security,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if ('admin' !== $this->security->getFirewallConfig($event->getRequest())?->getName()) {
            return;
        }

        if ($this->administrationAvailability->isEnabled()) {
            return;
        }

        throw new NotFoundHttpException();
    }
}
