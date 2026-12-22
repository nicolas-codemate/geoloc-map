<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\MapConfigNotFoundException;
use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationSourceInterface;
use App\Service\MapPageAddress;
use App\Service\MapPageVersion;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\WebLink\Link;
use Twig\Error\RuntimeError;

class MapController extends AbstractController
{
    public const string MAP_NAME_ROUTE_REQUIREMENT = '(?!admin(?:/|\z))[^/]++';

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
        MapPageVersion $mapPageVersion,
    ): Response {
        if (!$mapConfigurationSource->hasMapNamed($mapName)) {
            throw $this->createMapNotFoundException($mapName, $logger);
        }

        $this->sendEarlyHintsOfTheMapPage($assetPackages);

        try {
            return $this->render('map.html.twig', [
                'mapName' => $mapName,
                'height' => MapPageAddress::readHeightInPixels($request->query->all()[MapPageAddress::HEIGHT_QUERY_PARAMETER] ?? null),
                'mapPageVersion' => $mapPageVersion->value,
            ]);

        } catch (RuntimeError $exception) {
            if ($exception->getPrevious() instanceof MapConfigNotFoundException) {
                throw $this->createMapNotFoundException($mapName, $logger);
            }
            throw $exception;
        }
    }

    /**
     * Only what the page uses at once, since the browser warns about a preload left unused: the Leaflet marker icon
     * never is, the markers are drawn as inline SVG.
     *
     * PHP copies the headers of the early hints into the final response, next to the ones that response sets itself:
     * withdrawing them once sent leaves each header once in the page as in an error page.
     */
    private function sendEarlyHintsOfTheMapPage(Packages $assetPackages): void
    {
        $earlyHintsResponse = $this->sendEarlyHints([
            (new Link('preload', $assetPackages->getUrl('vendor/leaflet/dist/leaflet.min.css')))->withAttribute('as', 'style'),
        ]);

        // Under the CLI the output has already started, so no early hints went out and header_remove() would warn.
        if (headers_sent()) {
            return;
        }

        foreach ($earlyHintsResponse->headers->keys() as $headerName) {
            header_remove($headerName);
        }
    }

    private function createMapNotFoundException(string $mapName, LoggerInterface $logger): NotFoundHttpException
    {
        $logger->info(sprintf('Map config "%s" not found.', $mapName));

        return $this->createNotFoundException();
    }
}
