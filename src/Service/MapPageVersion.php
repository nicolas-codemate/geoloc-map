<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * The build of the container is fixed in the published image: the version stays the same when that image restarts, and
 * changes with every other image, even when only a template or a PHP class changed.
 */
final readonly class MapPageVersion
{
    public const string HEADER_NAME = 'X-Geoloc-Map-Version';

    // Added when the container is dumped, so it can be read at runtime but not injected
    private const string CONTAINER_BUILD_PARAMETER = 'container.build_id';

    public string $value;

    public function __construct(ParameterBagInterface $parameterBag)
    {
        $containerBuildId = $parameterBag->get(self::CONTAINER_BUILD_PARAMETER);
        assert(is_string($containerBuildId));
        $this->value = $containerBuildId;
    }
}
