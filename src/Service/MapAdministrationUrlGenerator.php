<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class MapAdministrationUrlGenerator
{
    public const string MAP_NAME_ROUTE_REQUIREMENT = '[^/]++';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * A name written outside the validation can contain "/", which no address can carry. The name is checked here
     * because the router only checks requirements when generating in debug mode.
     */
    public function generateEditUrlOrNull(string $mapName): ?string
    {
        $mapNameMatchesTheRoute = 1 === preg_match('#\A' . self::MAP_NAME_ROUTE_REQUIREMENT . '\z#', $mapName);
        if (!$mapNameMatchesTheRoute) {
            return null;
        }

        return $this->urlGenerator->generate('admin_map_edit', ['mapName' => $mapName]);
    }
}
