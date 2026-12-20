<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\MapConfigNotFoundException;
use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationSourceInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\WebLink\Link;
use Throwable;
use Twig\Error\RuntimeError;

class MapController extends AbstractController
{
    public const string MAP_NAME_ROUTE_REQUIREMENT = '(?!admin(?:/|\z))[^/]++';

    /**
     * Above twice the height of an 8K screen, a map only wastes the visitor's memory, and from 2^53 the browser can
     * no longer send the height back exactly, which breaks every refresh of the map.
     */
    public const int MAXIMUM_MAP_HEIGHT_IN_PIXELS = 10000;

    /**
     * "/admin" and "/admin/" are reserved for the administration, whatever the HTTP method: the compiled route
     * accepts a final "/", so excluding only "admin" would still route "/admin/" here.
     */
    #[Route('/{mapName}', name: 'map', requirements: ['mapName' => self::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET'], stateless: true)]
    public function __invoke(
        MapConfigBuilder $configBuilder,
        string $mapName,
        LoggerInterface $logger,
        Request $request,
        Packages $assetPackages,
        MapConfigurationSourceInterface $mapConfigurationSource,
    ): Response {
        $earlyHintsResponse = $mapConfigurationSource->hasMapNamed($mapName)
            ? $this->sendEarlyHintsOfTheMapPage($assetPackages)
            : null;

        try {
            // PHP copies the headers of the early hints into the final response: rendering into the response that sent
            // them keeps it from sending them a second time.
            return $this->render('map.html.twig', [
                'mapName' => $mapName,
                'height' => $this->readMapHeightInPixels($request),
            ], $earlyHintsResponse);

        } catch (Throwable $exception) {
            if (null !== $earlyHintsResponse) {
                $this->withdrawHeadersSentWithEarlyHints($earlyHintsResponse);
            }

            if ($exception instanceof RuntimeError && $exception->getPrevious() instanceof MapConfigNotFoundException) {
                $logger->info(sprintf('Map config "%s" not found.', $mapName));
                throw $this->createNotFoundException();
            }
            throw $exception;
        }
    }

    /**
     * Only what the page uses at once, since the browser warns about a preload left unused: the Leaflet marker icon
     * never is, the markers are drawn as inline SVG.
     */
    private function sendEarlyHintsOfTheMapPage(Packages $assetPackages): Response
    {
        return $this->sendEarlyHints([
            (new Link('preload', $assetPackages->getUrl('vendor/leaflet/dist/leaflet.min.css')))->withAttribute('as', 'style'),
        ]);
    }

    /**
     * The error page is another response: PHP would copy the headers of the early hints into it, next to the ones
     * that page sets itself.
     */
    private function withdrawHeadersSentWithEarlyHints(Response $earlyHintsResponse): void
    {
        // Under the CLI the output has already started, so no early hints went out and header_remove() would warn.
        if (headers_sent()) {
            return;
        }

        foreach ($earlyHintsResponse->headers->keys() as $headerName) {
            header_remove($headerName);
        }
    }

    /**
     * The height comes from the address of an embedded map: a value that is not a whole number between 1 and the
     * maximum falls back to the default height instead of rejecting the page.
     */
    private function readMapHeightInPixels(Request $request): ?int
    {
        $requestedHeight = $request->query->all()['height'] ?? null;
        if (!is_string($requestedHeight)) {
            return null;
        }

        return filter_var($requestedHeight, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAXIMUM_MAP_HEIGHT_IN_PIXELS], 'flags' => FILTER_NULL_ON_FAILURE]);
    }
}
