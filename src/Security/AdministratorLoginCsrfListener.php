<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\EventListener\CsrfProtectionListener;

/**
 * Runs before the login throttling (2080), so a request refused for its CSRF token costs no login attempt.
 * Otherwise any third-party page could lock the administrator out by posting to the login page from their browser.
 */
#[AsEventListener(priority: 2096)]
final readonly class AdministratorLoginCsrfListener
{
    public function __construct(
        #[Autowire(service: 'security.listener.csrf_protection')]
        private CsrfProtectionListener $csrfProtectionListener,
    ) {
    }

    public function __invoke(CheckPassportEvent $event): void
    {
        $this->csrfProtectionListener->checkPassport($event);
    }
}
