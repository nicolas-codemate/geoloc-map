<?php

declare(strict_types=1);


namespace App\Model;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

interface GeolocatableObjectInterface
{
    public string $name {
        get;
    }

    public string $url {
        get;
    }

    public string $method {
        get;
    }

    /**
     * @var array<string, mixed>
     */
    public array $queryParams {
        get;
    }

    public HttpClientInterface $httpClient {
        get;
    }

    public bool $sandbox {
        get;
    }

    public string $definitionFingerprint {
        get;
    }

    /**
     * The source revision in database mode, the definition fingerprint in json mode.
     */
    public string $sourceStatusKey {
        get;
    }

    public function requestGeolocationSource(): ResponseInterface;

    public function extractCoordinates(ResponseInterface $response): Coordinates;

    public function mockCoordinates(Coordinates $baseCoordinates): Coordinates;
}
