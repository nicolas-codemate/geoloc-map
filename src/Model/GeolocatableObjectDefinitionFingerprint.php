<?php

declare(strict_types=1);

namespace App\Model;

final class GeolocatableObjectDefinitionFingerprint
{
    /**
     * @param array<string, mixed> $definitionArguments the named arguments that define the object, without the HTTP client and the fingerprint itself
     */
    public static function compute(string $mapName, array $definitionArguments): string
    {
        return hash('xxh128', json_encode([$mapName, $definitionArguments], JSON_THROW_ON_ERROR));
    }
}
