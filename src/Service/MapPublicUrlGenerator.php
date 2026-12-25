<?php

declare(strict_types=1);

namespace App\Service;

use App\Controller\MapController;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class MapPublicUrlGenerator
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * A name imported from the configuration can be one the public route refuses (for example one containing "/",
     * or "." and ".."): it has no public address.
     */
    public function generateOrNull(string $mapName): ?string
    {
        try {
            return $this->urlGenerator->generate('map', ['mapName' => $mapName], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (InvalidParameterException) {
            return null;
        }
    }

    /**
     * The path only, never the host: behind a proxy that handles HTTPS, an address with a host could start with http://.
     */
    public function generatePathOrNull(string $mapName, ?int $heightInPixels): ?string
    {
        // The router ignores the "not admin" part of the requirement when it generates an address
        if (1 !== preg_match(sprintf('{^(?:%s)\z}su', MapController::MAP_NAME_ROUTE_REQUIREMENT), $mapName)) {
            return null;
        }

        try {
            return $this->urlGenerator->generate('map', ['mapName' => $mapName, MapHeight::QUERY_PARAMETER => $heightInPixels]);
        } catch (InvalidParameterException) {
            return null;
        }
    }
}
