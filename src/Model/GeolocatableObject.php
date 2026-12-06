<?php

declare(strict_types=1);


namespace App\Model;

use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use Symfony\Component\Clock\DatePoint;
use Symfony\Contracts\HttpClient\HttpClientInterface;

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
    ) {
    }

    public function fetchGeolocationData(): ?Coordinates
    {
        $response = $this->httpClient->request($this->method, $this->url, [
            'headers' => [
                'ngrok-skip-browser-warning' => 0, // to ease testing
            ],
            'query' => $this->queryParams,
        ]);

        $data = $response->toArray();

        $latitude = $this->extractValueAtPath($data, $this->latitudeJsonPath);
        $longitude = $this->extractValueAtPath($data, $this->longitudeJsonPath);

        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            throw new InvalidCoordinateException(
                sprintf(
                    'Invalid coordinate values (latitude: %s, longitude : %s).',
                    json_encode($latitude),
                    json_encode($longitude),
                )
            );
        }

        return new Coordinates(
            latitude: (float)$latitude,
            longitude: (float)$longitude,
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
                throw new InvalidCoordinatePathException(
                    sprintf('Segment "%s" of path "%s" not found: the value before it is not an object or a list.', $segment, $jsonPath)
                );
            }

            if (!array_key_exists($segment, $currentValue)) {
                $availableKeys = implode(', ', array_map(
                    static fn (int|string $key): string => sprintf('"%s"', $key),
                    array_keys($currentValue),
                ));

                throw new InvalidCoordinatePathException(
                    sprintf('Segment "%s" of path "%s" not found. Available keys at this level: %s', $segment, $jsonPath, $availableKeys)
                );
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
