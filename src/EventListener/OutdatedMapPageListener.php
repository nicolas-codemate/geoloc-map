<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Security\ThrowableLogDescriber;
use App\Service\MapConfigurationSourceInterface;
use App\Service\MapHeight;
use App\Service\MapPublicUrlGenerator;
use App\Twig\Components\MapLive;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\UX\LiveComponent\Exception\HydrationException;
use Throwable;

/**
 * A map page opened before an update sends values that the new version refuses. Live Component turns this redirect into
 * the answer that the JavaScript of every version follows, so the page goes back to its map instead of showing an error.
 *
 * Runs before the listener that logs the exceptions (0): a page opened before an update is not an error.
 */
#[AsEventListener(KernelEvents::EXCEPTION, priority: 10)]
final readonly class OutdatedMapPageListener
{
    public function __construct(
        private MapConfigurationSourceInterface $mapConfigurationSource,
        private MapPublicUrlGenerator $mapPublicUrlGenerator,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$event->getThrowable() instanceof HydrationException || MapLive::COMPONENT_NAME !== $request->attributes->get('_live_component')) {
            return;
        }

        $mapPagePath = $this->findMapPagePath($request);
        if (null === $mapPagePath) {
            return;
        }

        $this->logger->info('A map page opened with another version is sent back to its map.');
        $event->setResponse(new RedirectResponse($mapPagePath));
    }

    /**
     * The values of the page were refused, so nobody vouches for them: the name must be the one of a served map, and
     * the address is built from the route of the maps.
     */
    private function findMapPagePath(Request $request): ?string
    {
        $refusedProps = $request->attributes->get('_live_request_data')['props'] ?? [];
        $mapName = $refusedProps['mapName'] ?? null;
        if (!is_string($mapName)) {
            return null;
        }

        try {
            if (!$this->mapConfigurationSource->hasMapNamed($mapName)) {
                return null;
            }

            return $this->mapPublicUrlGenerator->generatePathOrNull($mapName, MapHeight::readInPixels($refusedProps['height'] ?? null));
        } catch (Throwable $exception) {
            $this->logger->error(sprintf('The address of an outdated map page could not be found (%s)', ThrowableLogDescriber::describe($exception)));

            return null;
        }
    }
}
