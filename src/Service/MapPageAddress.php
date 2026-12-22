<?php

declare(strict_types=1);

namespace App\Service;

use App\Controller\MapController;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class MapPageAddress
{
    public const string HEIGHT_QUERY_PARAMETER = 'height';

    /**
     * Above twice the height of an 8K screen, a map only wastes the visitor's memory, and from 2^53 the browser can
     * no longer send the height back exactly, which breaks every refresh of the map.
     */
    public const int MAXIMUM_MAP_HEIGHT_IN_PIXELS = 10000;

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * The path only, never the host: behind a proxy that handles HTTPS, an address with a host could start with http://.
     *
     * Null when no map page has this name: the router does not check the "not admin" part of the route it generates.
     */
    public function findPath(string $mapName, ?int $heightInPixels): ?string
    {
        if (1 !== preg_match('{^' . MapController::MAP_NAME_ROUTE_REQUIREMENT . '$}D', $mapName)) {
            return null;
        }

        $pathParameters = ['mapName' => $mapName];
        if (null !== $heightInPixels) {
            $pathParameters[self::HEIGHT_QUERY_PARAMETER] = $heightInPixels;
        }

        return $this->urlGenerator->generate('map', $pathParameters);
    }

    /**
     * Null when the value is not a whole number between 1 and the maximum: the map then takes its default height.
     */
    public static function readHeightInPixels(mixed $height): ?int
    {
        if (!is_string($height) && !is_int($height)) {
            return null;
        }

        return filter_var($height, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAXIMUM_MAP_HEIGHT_IN_PIXELS], 'flags' => FILTER_NULL_ON_FAILURE]);
    }
}
