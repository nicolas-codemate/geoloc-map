<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class MapAdministrationUrlGenerator
{
    public const string MAP_NAME_ROUTE_REQUIREMENT = '[^/]++';

    private const array DOT_SEGMENT_MAP_NAMES = ['.', '..'];

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * A name written outside the validation can contain "/" or be "." or "..", which no address can carry: a browser
     * resolves a "." or ".." path segment before sending the request. The name is checked here because the router
     * refuses these names with an exception in debug mode only, and returns an empty address otherwise.
     */
    public function generateEditUrlOrNull(string $mapName): ?string
    {
        $mapNameMatchesTheRoute = 1 === preg_match('#\A' . self::MAP_NAME_ROUTE_REQUIREMENT . '\z#', $mapName);
        if (!$mapNameMatchesTheRoute || in_array($mapName, self::DOT_SEGMENT_MAP_NAMES, true)) {
            return null;
        }

        return $this->urlGenerator->generate('admin_map_edit', ['mapName' => $mapName]);
    }
}
