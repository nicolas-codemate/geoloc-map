<?php

declare(strict_types=1);

namespace App\Service;

interface RawMapConfigurationReaderInterface
{
    /**
     * @return array<int|string, mixed> the decoded GEOLOC_OBJECTS value, entries of any type included
     */
    public function readDecodedConfiguration(): array;
}
