<?php

declare(strict_types=1);


namespace App\Model;

use App\Exception\CoordinateOutOfRangeException;
use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use Symfony\Component\Clock\DatePoint;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class GeolocatableObject implements GeolocatableObjectInterface
{
    /**
     * @param array<string, mixed> $queryParams
     */
    public function __construct(
        public string $name,
        public string $url,
        public string $method,
        public array $queryParams,
        public string $latitudeJsonPath,
        public string $longitudeJsonPath,
        public HttpClientInterface $httpClient,
        public bool $sandbox,
        public string $definitionFingerprint,
    ) {
    }

    /**
     * @param array{
     *     name: string,
     *     url: string,
     *     method: string,
     *     queryParams: array<string, mixed>,
     *     latitudeJsonPath: string,
     *     longitudeJsonPath: string,
     *     sandbox: bool,
     * } $definitionArguments
     */
    public static function fromDefinition(string $mapName, array $definitionArguments, HttpClientInterface $httpClient): self
    {
        return new self(
            ...$definitionArguments,
            httpClient: $httpClient,
            definitionFingerprint: GeolocatableObjectDefinitionFingerprint::compute($mapName, $definitionArguments),
        );
    }

    public function fetchGeolocationData(): Coordinates
    {
        return $this->extractCoordinates($this->requestGeolocationSource());
    }

    public function requestGeolocationSource(): ResponseInterface
    {
        return $this->httpClient->request($this->method, $this->url, [
            'headers' => [
                'ngrok-skip-browser-warning' => 0, // to ease testing
            ],
            'query' => $this->queryParams,
        ]);
    }

    public function extractCoordinates(ResponseInterface $response): Coordinates
    {
        $data = $response->toArray();

        $latitude = $this->extractValueAtPath($data, $this->latitudeJsonPath);
        $longitude = $this->extractValueAtPath($data, $this->longitudeJsonPath);

        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            throw InvalidCoordinateException::nonNumericValues($latitude, $longitude);
        }

        $latitudeAsFloat = (float)$latitude;
        $longitudeAsFloat = (float)$longitude;

        if (!is_finite($latitudeAsFloat) || $latitudeAsFloat < Coordinates::MINIMUM_LATITUDE || $latitudeAsFloat > Coordinates::MAXIMUM_LATITUDE) {
            throw CoordinateOutOfRangeException::outOfRange('latitude', $latitude, $latitude, $longitude);
        }

        if (!is_finite($longitudeAsFloat) || $longitudeAsFloat < Coordinates::MINIMUM_LONGITUDE || $longitudeAsFloat > Coordinates::MAXIMUM_LONGITUDE) {
            throw CoordinateOutOfRangeException::outOfRange('longitude', $longitude, $latitude, $longitude);
        }

        return new Coordinates(
            latitude: $latitudeAsFloat,
            longitude: $longitudeAsFloat,
            dateTime: new DatePoint(),
        );
    }

    /**
     * @param array<mixed> $responseData
     */
    private function extractValueAtPath(array $responseData, string $jsonPath): mixed
    {
        if (array_key_exists($jsonPath, $responseData)) {
            return $responseData[$jsonPath];
        }

        $currentValue = $responseData;

        foreach (explode('.', $jsonPath) as $segment) {
            if (!is_array($currentValue)) {
                throw InvalidCoordinatePathException::valueBeforeSegmentIsNotAnArray($segment, $jsonPath);
            }

            if (!array_key_exists($segment, $currentValue)) {
                throw InvalidCoordinatePathException::segmentNotFound($segment, $jsonPath, array_keys($currentValue));
            }

            $currentValue = $currentValue[$segment];
        }

        return $currentValue;
    }

    public function mockCoordinates(Coordinates $baseCoordinates): Coordinates
    {
        // introduce a small random variation, but occasionally use a larger one
        $variationFactor = random_int(1, 10) === 10 ? 5_000 : 30_000;

        $deltaLatitude = (random_int(1, 9) / $variationFactor) * (random_int(0, 1) ? 1 : -1);
        $deltaLongitude = (random_int(1, 9) / $variationFactor) * (random_int(0, 1) ? 1 : -1);

        $newLatitude = $baseCoordinates->latitude + $deltaLatitude;
        $newLongitude = $baseCoordinates->longitude + $deltaLongitude;

        return new Coordinates(
            latitude: $newLatitude,
            longitude: $newLongitude,
            dateTime: new DatePoint(),
        );
    }
}
