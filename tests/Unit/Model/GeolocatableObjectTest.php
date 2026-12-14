<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Exception\CoordinateOutOfRangeException;
use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\Model\Coordinates;
use App\Model\GeolocatableObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class GeolocatableObjectTest extends TestCase
{
    private function readCoordinatesFromTheSource(GeolocatableObject $geolocatableObject): Coordinates
    {
        return $geolocatableObject->extractCoordinates($geolocatableObject->requestGeolocationSource());
    }

    /**
     * @param array<mixed> $responseBody
     */
    private function buildObjectAnswering(array $responseBody, string $latitudeJsonPath, string $longitudeJsonPath, ?ClockInterface $clock = null): GeolocatableObject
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
            sourceStatusKey: 'test-source-status-key',
            clock: $clock ?? new Clock(),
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
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function coordinatesOutOfRangeProvider(): iterable
    {
        yield 'infinite latitude' => ['{"lat": 1e999, "lng": 2.1}', 'latitude', INF];
        yield 'latitude above the maximum' => ['{"lat": 123.4, "lng": 2.1}', 'latitude', 123.4];
        yield 'latitude below the minimum' => ['{"lat": -90.5, "lng": 2.1}', 'latitude', -90.5];
        yield 'longitude above the maximum' => ['{"lat": 48.1, "lng": 181}', 'longitude', 181];
        yield 'longitude below the minimum' => ['{"lat": 48.1, "lng": "-180.1"}', 'longitude', '-180.1'];
        yield 'infinite longitude' => ['{"lat": 48.1, "lng": -1e999}', 'longitude', -INF];
    }

    #[DataProvider('coordinatesOutOfRangeProvider')]
    public function testCoordinateOutsideItsRangeIsRefused(string $responseBody, string $expectedCoordinateLabel, mixed $expectedReceivedValue): void
    {
        $geolocatableObject = new GeolocatableObject(
            name: 'Test object',
            url: 'https://example.test/position',
            method: 'GET',
            queryParams: [],
            latitudeJsonPath: 'lat',
            longitudeJsonPath: 'lng',
            httpClient: new MockHttpClient(new MockResponse($responseBody)),
            sandbox: false,
            definitionFingerprint: 'test-fingerprint',
            sourceStatusKey: 'test-source-status-key',
            clock: new Clock(),
        );

        try {
            $this->readCoordinatesFromTheSource($geolocatableObject);
            $this->fail('A CoordinateOutOfRangeException was expected.');
        } catch (CoordinateOutOfRangeException $exception) {
            $this->assertSame($expectedCoordinateLabel, $exception->coordinateLabel);
            $this->assertSame($expectedReceivedValue, $exception->receivedValue);
        }
    }

    public function testCoordinatesOnTheBoundsAreAccepted(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(['lat' => -90, 'lng' => 180], 'lat', 'lng');

        $coordinates = $this->readCoordinatesFromTheSource($geolocatableObject);

        $this->assertSame(-90.0, $coordinates->latitude);
        $this->assertSame(180.0, $coordinates->longitude);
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

        $coordinates = $this->readCoordinatesFromTheSource($geolocatableObject);

        $this->assertSame($expectedLatitude, $coordinates->latitude);
        $this->assertSame($expectedLongitude, $coordinates->longitude);
    }

    public function testCoordinatesAreDatedWithTheInjectedClock(): void
    {
        $clock = new MockClock('2026-03-10 10:00:00');
        $geolocatableObject = $this->buildObjectAnswering(['lat' => 48.1, 'lng' => 2.2], 'lat', 'lng', $clock);

        $fetchedCoordinates = $this->readCoordinatesFromTheSource($geolocatableObject);
        $mockedCoordinates = $geolocatableObject->mockCoordinates($fetchedCoordinates);

        $this->assertEquals($clock->now(), $fetchedCoordinates->dateTime);
        $this->assertEquals($clock->now(), $mockedCoordinates->dateTime);
    }

    public function testMissingNestedSegmentNamesTheSegmentAndTheAvailableKeys(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => ['latitude' => 48.1, 'longitude' => 2.2]],
            'data.lat',
            'data.longitude',
        );

        try {
            $this->readCoordinatesFromTheSource($geolocatableObject);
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
            $this->readCoordinatesFromTheSource($geolocatableObject);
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
            $this->readCoordinatesFromTheSource($geolocatableObject);
            $this->fail('An InvalidCoordinateException was expected.');
        } catch (InvalidCoordinateException $exception) {
            $this->assertSame(['latitude' => 48.1, 'longitude' => 2.2], $exception->latitudeValue);
            $this->assertSame(2.2, $exception->longitudeValue);
            $this->assertSame(
                'Invalid coordinate: Invalid coordinate values (latitude: {"latitude":48.1,"longitude":2.2}, longitude: 2.2).',
                $exception->getMessage(),
            );
        }
    }

    public function testNullValueAtPathIsReportedAsInvalidCoordinate(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(['lat' => null, 'lng' => 2.2], 'lat', 'lng');

        try {
            $this->readCoordinatesFromTheSource($geolocatableObject);
            $this->fail('An InvalidCoordinateException was expected.');
        } catch (InvalidCoordinateException $exception) {
            $this->assertNull($exception->latitudeValue);
            $this->assertSame(2.2, $exception->longitudeValue);
        }
    }
}
