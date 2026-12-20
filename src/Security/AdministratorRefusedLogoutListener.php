<?php

declare(strict_types=1);

namespace App\Security;

use App\Form\ExpiredFormMessage;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\LogoutException;

/**
 * Runs before the firewall (1), which answers a refused logout with the generic 403 error page.
 * The logout form of a tab opened before the last login carries the token of a previous session: the session stays open,
 * so that no third-party page can log the administrator out, and the administrator is told to start again.
 */
#[AsEventListener(KernelEvents::EXCEPTION, priority: 2)]
final readonly class AdministratorRefusedLogoutListener
{
    private const string FIREWALL_NAME = 'admin';

    public function __construct(
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof LogoutException) {
            return;
        }

        $request = $event->getRequest();
        if (self::FIREWALL_NAME !== $this->security->getFirewallConfig($request)?->getName()) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $this->addExpiredFormMessageOnce($session);
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('admin_map_list'), Response::HTTP_SEE_OTHER));
    }

    /**
     * A double click on the button sends two logouts before any page shows the message.
     */
    private function addExpiredFormMessageOnce(FlashBagAwareSessionInterface $session): void
    {
        $flashBag = $session->getFlashBag();
        if (in_array(ExpiredFormMessage::TEXT, $flashBag->peek('error'), true)) {
            return;
        }

        $flashBag->add('error', ExpiredFormMessage::TEXT);
    }
}
