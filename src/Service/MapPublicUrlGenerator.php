<?php

declare(strict_types=1);

namespace App\Service;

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
     * or "." and ".."). In debug mode the router throws for both; otherwise it returns an empty address for "." and ".."
     * only, since it does not check the route requirement outside debug mode.
     */
    public function generateOrNull(string $mapName): ?string
    {
        try {
            $publicUrl = $this->urlGenerator->generate('map', ['mapName' => $mapName], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (InvalidParameterException) {
            return null;
        }

        return '' === $publicUrl ? null : $publicUrl;
    }
}
