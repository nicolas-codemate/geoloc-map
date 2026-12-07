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
        // serialize() accepts any bytes, where json_encode() rejects a value that is not valid UTF-8.
        return hash('xxh128', serialize([$mapName, $definitionArguments]));
    }
}
