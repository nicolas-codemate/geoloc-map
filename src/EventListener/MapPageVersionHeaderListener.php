<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\MapPageVersion;
use App\Twig\Components\MapLive;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs after Live Component (0), which replaces the response of a redirect.
 */
#[AsEventListener(KernelEvents::RESPONSE, priority: -16)]
final readonly class MapPageVersionHeaderListener
{
    public function __construct(
        private MapPageVersion $mapPageVersion,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if (MapLive::COMPONENT_NAME !== $event->getRequest()->attributes->get('_live_component')) {
            return;
        }

        $event->getResponse()->headers->set(MapPageVersion::HEADER_NAME, $this->mapPageVersion->value);
    }
}
