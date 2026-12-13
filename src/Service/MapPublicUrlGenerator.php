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
     * or "." and ".."). The router throws in debug mode and returns an empty address otherwise.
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
