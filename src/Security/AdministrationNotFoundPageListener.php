<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Runs after the error listener logs the exception (0) and before it renders the generic error page (-128).
 * A disabled administration keeps the generic page: it must not reveal that an administration exists, nor start a session.
 */
#[AsEventListener(KernelEvents::EXCEPTION, priority: -64)]
final readonly class AdministrationNotFoundPageListener
{
    public function __construct(
        private AdministrationAvailability $administrationAvailability,
        private Security $security,
        private Environment $twig,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if (!$event->getThrowable() instanceof NotFoundHttpException) {
            return;
        }

        if ('admin' !== $this->security->getFirewallConfig($event->getRequest())?->getName()) {
            return;
        }

        if (!$this->administrationAvailability->isEnabled()) {
            return;
        }

        $event->setResponse(new Response(
            $this->twig->render('admin/not_found.html.twig'),
            Response::HTTP_NOT_FOUND,
        ));
    }
}
