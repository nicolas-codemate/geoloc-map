<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class MapAdministrationUrlGenerator
{
    public const string MAP_NAME_ROUTE_REQUIREMENT = '[^/]++';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * A name written outside the validation can contain "/" or be "." or "..", which no address can carry: a browser
     * resolves a "." or ".." path segment before sending the request.
     */
    public function generateEditUrlOrNull(string $mapName): ?string
    {
        try {
            return $this->urlGenerator->generate('admin_map_edit', ['mapName' => $mapName]);
        } catch (InvalidParameterException) {
            return null;
        }
    }
}
