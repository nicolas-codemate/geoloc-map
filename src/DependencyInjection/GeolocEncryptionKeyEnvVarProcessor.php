<?php

declare(strict_types=1);

namespace App\DependencyInjection;

use App\Service\GeolocEncryptionKeySource;
use Closure;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * Gives the key of GeolocEncryptionKeySource, which reads GEOLOC_ENCRYPTION_KEY itself and falls back to the key file.
 * No key gives an empty string, as an empty variable did.
 *
 * Usage: %env(geoloc_encryption_key:GEOLOC_ENCRYPTION_KEY)%
 */
final readonly class GeolocEncryptionKeyEnvVarProcessor implements EnvVarProcessorInterface
{
    public function __construct(
        private GeolocEncryptionKeySource $geolocEncryptionKeySource,
    ) {
    }

    public function getEnv(string $prefix, string $name, Closure $getEnv): string
    {
        return $this->geolocEncryptionKeySource->find()->encodedKey ?? '';
    }

    public static function getProvidedTypes(): array
    {
        return [
            'geoloc_encryption_key' => 'string',
        ];
    }
}
