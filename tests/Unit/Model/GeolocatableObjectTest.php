<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\Model\GeolocatableObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class GeolocatableObjectTest extends TestCase
{
    /**
     * @param array<mixed> $responseBody
     */
    private function buildObjectAnswering(array $responseBody, string $latitudeJsonPath, string $longitudeJsonPath): GeolocatableObject
    {
        $httpClient = new MockHttpClient(
            new MockResponse(json_encode($responseBody, JSON_THROW_ON_ERROR))
        );

        return new GeolocatableObject(
            name: 'Test object',
            url: 'https://example.test/position',
            method: 'GET',
            queryParams: [],
            latitudeJsonPath: $latitudeJsonPath,
            longitudeJsonPath: $longitudeJsonPath,
            httpClient: $httpClient,
            sandbox: false,
            definitionFingerprint: 'test-fingerprint',
        );
    }

    /**
     * @return iterable<string, array{array<mixed>, string, string, float, float}>
     */
    public static function readablePathProvider(): iterable
    {
        yield 'top-level keys' => [['lat' => 48.1, 'lng' => 2.2], 'lat', 'lng', 48.1, 2.2];
        yield 'nested path' => [['data' => ['latitude' => 48.1, 'longitude' => 2.2]], 'data.latitude', 'data.longitude', 48.1, 2.2];
        yield 'numeric top-level keys' => [['779' => '48.1', '780' => '2.2'], '779', '780', 48.1, 2.2];
        yield 'top-level key containing a dot wins over nested path' => [
            ['data.latitude' => 1.0, 'data.longitude' => 3.0, 'data' => ['latitude' => 2.0, 'longitude' => 4.0]],
            'data.latitude',
            'data.longitude',
            1.0,
            3.0,
        ];
        yield 'item of a list' => [['positions' => [['lat' => 48.1, 'lng' => 2.2]]], 'positions.0.lat', 'positions.0.lng', 48.1, 2.2];
    }

    /**
     * @param array<mixed> $responseBody
     */
    #[DataProvider('readablePathProvider')]
    public function testReadsCoordinatesAtPath(
        array $responseBody,
        string $latitudeJsonPath,
        string $longitudeJsonPath,
        float $expectedLatitude,
        float $expectedLongitude,
    ): void {
        $geolocatableObject = $this->buildObjectAnswering($responseBody, $latitudeJsonPath, $longitudeJsonPath);

        $coordinates = $geolocatableObject->fetchGeolocationData();

        $this->assertNotNull($coordinates);
        $this->assertSame($expectedLatitude, $coordinates->latitude);
        $this->assertSame($expectedLongitude, $coordinates->longitude);
    }

    public function testMissingNestedSegmentNamesTheSegmentAndTheAvailableKeys(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => ['latitude' => 48.1, 'longitude' => 2.2]],
            'data.lat',
            'data.longitude',
        );

        try {
            $geolocatableObject->fetchGeolocationData();
            $this->fail('An InvalidCoordinatePathException was expected.');
        } catch (InvalidCoordinatePathException $exception) {
            $this->assertSame(
                'Invalid coordinate path: Segment "lat" of path "data.lat" not found. Available keys at this level: "latitude", "longitude"',
                $exception->getMessage(),
            );
            $this->assertSame('data.lat', $exception->jsonPath);
            $this->assertSame('lat', $exception->missingSegment);
            $this->assertSame(['latitude', 'longitude'], $exception->availableKeys);
        }
    }

    public function testPathThroughAScalarValueIsReportedAsNotAnArray(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => 12, 'lng' => 2.2],
            'data.latitude',
            'lng',
        );

        try {
            $geolocatableObject->fetchGeolocationData();
            $this->fail('An InvalidCoordinatePathException was expected.');
        } catch (InvalidCoordinatePathException $exception) {
            $this->assertSame(
                'Invalid coordinate path: Segment "latitude" of path "data.latitude" not found: the value before it is not an object or a list.',
                $exception->getMessage(),
            );
            $this->assertSame('data.latitude', $exception->jsonPath);
            $this->assertSame('latitude', $exception->missingSegment);
            $this->assertNull($exception->availableKeys);
        }
    }

    public function testPathPointingToAnObjectIsReportedAsInvalidCoordinate(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => ['latitude' => 48.1, 'longitude' => 2.2]],
            'data',
            'data.longitude',
        );

        try {
            $geolocatableObject->fetchGeolocationData();
            $this->fail('An InvalidCoordinateException was expected.');
        } catch (InvalidCoordinateException $exception) {
            $this->assertSame(['latitude' => 48.1, 'longitude' => 2.2], $exception->latitudeValue);
            $this->assertSame(2.2, $exception->longitudeValue);
            $this->assertSame(
                'Invalid coordinate: Invalid coordinate values (latitude: {"latitude":48.1,"longitude":2.2}, longitude : 2.2).',
                $exception->getMessage(),
            );
        }
    }

    public function testNullValueAtPathIsReportedAsInvalidCoordinate(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(['lat' => null, 'lng' => 2.2], 'lat', 'lng');

        try {
            $geolocatableObject->fetchGeolocationData();
            $this->fail('An InvalidCoordinateException was expected.');
        } catch (InvalidCoordinateException $exception) {
            $this->assertNull($exception->latitudeValue);
            $this->assertSame(2.2, $exception->longitudeValue);
        }
    }
}
