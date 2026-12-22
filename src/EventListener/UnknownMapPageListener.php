<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Exception\UnknownMapException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Runs before the listener that logs the exceptions (0): the address of a renamed or deleted map is not an error, and an
 * open tab keeps asking for the source states of its map every 30 seconds.
 */
#[AsEventListener(KernelEvents::EXCEPTION, priority: 10)]
final readonly class UnknownMapPageListener
{
    public function __construct(
        private Environment $twig,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof UnknownMapException) {
            return;
        }

        $event->setResponse(new Response(
            $this->twig->render('admin/map/not_found.html.twig'),
            Response::HTTP_NOT_FOUND,
        ));
    }
}
