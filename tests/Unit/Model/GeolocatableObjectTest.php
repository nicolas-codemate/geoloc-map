<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Exception\InvalidCoordinateException;
use App\Exception\InvalidCoordinatePathException;
use App\Model\GeolocatableObject;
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
        );
    }

    public function testReadsCoordinatesFromTopLevelKeys(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(['lat' => 48.1, 'lng' => 2.2], 'lat', 'lng');

        $coordinates = $geolocatableObject->fetchGeolocationData();

        $this->assertSame(48.1, $coordinates->latitude);
        $this->assertSame(2.2, $coordinates->longitude);
    }

    public function testReadsCoordinatesFromNestedPath(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => ['latitude' => 48.1, 'longitude' => 2.2]],
            'data.latitude',
            'data.longitude',
        );

        $coordinates = $geolocatableObject->fetchGeolocationData();

        $this->assertSame(48.1, $coordinates->latitude);
        $this->assertSame(2.2, $coordinates->longitude);
    }

    public function testReadsCoordinatesFromNumericTopLevelKeys(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(['779' => '48.1', '780' => '2.2'], '779', '780');

        $coordinates = $geolocatableObject->fetchGeolocationData();

        $this->assertSame(48.1, $coordinates->latitude);
        $this->assertSame(2.2, $coordinates->longitude);
    }

    public function testTopLevelKeyContainingADotWinsOverNestedPath(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            [
                'data.latitude' => 1.0,
                'data.longitude' => 3.0,
                'data' => ['latitude' => 2.0, 'longitude' => 4.0],
            ],
            'data.latitude',
            'data.longitude',
        );

        $coordinates = $geolocatableObject->fetchGeolocationData();

        $this->assertSame(1.0, $coordinates->latitude);
        $this->assertSame(3.0, $coordinates->longitude);
    }

    public function testReadsCoordinatesFromAnItemOfAList(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['positions' => [['lat' => 48.1, 'lng' => 2.2]]],
            'positions.0.lat',
            'positions.0.lng',
        );

        $coordinates = $geolocatableObject->fetchGeolocationData();

        $this->assertSame(48.1, $coordinates->latitude);
        $this->assertSame(2.2, $coordinates->longitude);
    }

    public function testMissingNestedSegmentNamesTheSegmentAndTheAvailableKeys(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => ['latitude' => 48.1, 'longitude' => 2.2]],
            'data.lat',
            'data.longitude',
        );

        $this->expectException(InvalidCoordinatePathException::class);
        $this->expectExceptionMessage('Segment "lat" of path "data.lat" not found. Available keys at this level: "latitude", "longitude"');

        $geolocatableObject->fetchGeolocationData();
    }

    public function testPathThroughAScalarValueIsReportedAsNotAnArray(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => 12, 'lng' => 2.2],
            'data.latitude',
            'lng',
        );

        $this->expectException(InvalidCoordinatePathException::class);
        $this->expectExceptionMessage('Segment "latitude" of path "data.latitude" not found: the value before it is not an object or a list.');

        $geolocatableObject->fetchGeolocationData();
    }

    public function testPathPointingToAnObjectIsReportedAsInvalidCoordinate(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(
            ['data' => ['latitude' => 48.1, 'longitude' => 2.2]],
            'data',
            'data.longitude',
        );

        $this->expectException(InvalidCoordinateException::class);

        $geolocatableObject->fetchGeolocationData();
    }

    public function testNullValueAtPathIsReportedAsInvalidCoordinate(): void
    {
        $geolocatableObject = $this->buildObjectAnswering(['lat' => null, 'lng' => 2.2], 'lat', 'lng');

        $this->expectException(InvalidCoordinateException::class);

        $geolocatableObject->fetchGeolocationData();
    }
}
