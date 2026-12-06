<?php

declare(strict_types=1);

namespace App\Security;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

#[WithMonologChannel('admin_authentication')]
final readonly class AdministratorLoginLogListener
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $this->logger->info('Administrator logged in.', [
            'client_ip' => $event->getRequest()->getClientIp(),
        ]);
    }

    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $this->logger->warning('Administrator login refused.', [
            'client_ip' => $event->getRequest()->getClientIp(),
            'reason' => $event->getException()->getMessageKey(),
        ]);
    }
}
