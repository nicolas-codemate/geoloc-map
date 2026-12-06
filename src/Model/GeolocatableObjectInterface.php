<?php

declare(strict_types=1);


namespace App\Model;

use Symfony\Contracts\HttpClient\HttpClientInterface;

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

    public string $latitudeJsonPath {
        get;
    }

    public string $longitudeJsonPath {
        get;
    }

    public HttpClientInterface $httpClient {
        get;
    }

    public bool $sandbox {
        get;
    }

    public function fetchGeolocationData(): ?Coordinates;

    public function mockCoordinates(Coordinates $baseCoordinates): Coordinates;
}
