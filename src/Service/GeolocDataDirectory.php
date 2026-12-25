<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Inject it through a service closure: GEOLOC_DATA_DIR is then resolved, and refused when empty, in database mode only.
 */
final readonly class GeolocDataDirectory
{
    public function __construct(
        #[Autowire(env: 'project_path:GEOLOC_DATA_DIR')]
        public string $path,
    ) {
    }
}
