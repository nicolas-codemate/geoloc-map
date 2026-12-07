<?php

declare(strict_types=1);

namespace App\Tests\Unit\Form\Model;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Enum\GeolocationSourceType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Form\Model\QueryParameterSettings;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class GeolocatedObjectSettingsTest extends TestCase
{
    private const array STORED_QUERY_PARAMETERS = [
        'device_id' => 'truck-7',
        'api_key' => 'stored-secret-value',
        'units' => ['metric'],
        'limit' => 12,
    ];

    public function testEmptySecretKeepsTheStoredValue(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('api_key', null, 'api_key'),
        ]);

        $this->assertSame(
            ['api_key' => 'stored-secret-value'],
            $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS),
        );
    }

    public function testFilledSecretReplacesTheStoredValue(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('api_key', 'new-secret-value', 'api_key'),
        ]);

        $this->assertSame(
            ['api_key' => 'new-secret-value'],
            $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS),
        );
    }

    public function testMissingRowDropsTheKey(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('device_id', 'truck-7', 'device_id'),
        ]);

        $this->assertSame(['device_id' => 'truck-7'], $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS));
    }

    public function testSecretRenamedToAnotherSecretKeepsTheStoredValue(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('access_token', null, 'api_key'),
        ]);

        $this->assertSame(
            ['access_token' => 'stored-secret-value'],
            $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS),
        );
    }

    public function testSecretRenamedToNonSecretNeverCopiesTheStoredValue(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('label', null, 'api_key'),
        ]);

        $this->assertSame(['label' => ''], $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS));
    }

    public function testRowKeepsItsStoredValueWhenRowsAreReordered(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('device_id', 'truck-7', 'device_id'),
            $this->createRow('api_key', null, 'api_key'),
        ]);
        $geolocatedObjectSettings->queryParameters = array_reverse($geolocatedObjectSettings->queryParameters);

        $this->assertSame(
            ['api_key' => 'stored-secret-value', 'device_id' => 'truck-7'],
            $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS),
        );
    }

    public function testUnchangedJsonTextKeepsTheImportedTypedValues(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('units', '["metric"]', 'units'),
            $this->createRow('limit', '12', 'limit'),
        ]);

        $this->assertSame(
            ['units' => ['metric'], 'limit' => 12],
            $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS),
        );
    }

    public function testEditedTextBecomesAString(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('limit', '13', 'limit'),
        ]);

        $this->assertSame(['limit' => '13'], $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS));
    }

    public function testClearedNonSecretValueIsStoredAsAnEmptyString(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('device_id', null, 'device_id'),
        ]);

        $this->assertSame(['device_id' => ''], $geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS));
    }

    public function testNewRowIsStoredAsTyped(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('api_key', 'first-secret', null),
            $this->createRow('device_id', '42', null),
        ]);

        $this->assertSame(['api_key' => 'first-secret', 'device_id' => '42'], $geolocatedObjectSettings->toQueryParameterValues(null));
    }

    public function testForgedStoredKeyOfAnObjectWithoutParametersStoresAnEmptyValue(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([
            $this->createRow('api_key', null, 'api_key'),
        ]);

        $this->assertSame(['api_key' => ''], $geolocatedObjectSettings->toQueryParameterValues(null));
    }

    public function testNoRowGivesNull(): void
    {
        $geolocatedObjectSettings = $this->createSettingsWithRows([]);

        $this->assertNull($geolocatedObjectSettings->toQueryParameterValues(self::STORED_QUERY_PARAMETERS));
    }

    public function testSettingsFromAStoredObjectNeverHoldASecretValue(): void
    {
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, 5000, 600, null, new DateTimeImmutable('2026-12-06 10:00:00'));
        $geolocatedObject = new GeolocatedObjectDefinition(
            $mapDefinition,
            0,
            'My Vehicle',
            'https://api.example.com/position',
            self::STORED_QUERY_PARAMETERS,
            'data.latitude',
            'data.longitude',
            false,
        );

        $geolocatedObjectSettings = GeolocatedObjectSettings::fromGeolocatedObjectDefinition($mapDefinition, $geolocatedObject);

        $this->assertSame('My Vehicle', $geolocatedObjectSettings->name);
        $this->assertSame(GeolocationSourceType::Http, $geolocatedObjectSettings->sourceType);
        $this->assertSame('https://api.example.com/position', $geolocatedObjectSettings->url);
        $this->assertSame('data.latitude', $geolocatedObjectSettings->latitudeJsonPath);
        $this->assertSame('data.longitude', $geolocatedObjectSettings->longitudeJsonPath);
        $this->assertSame(['api_key'], $geolocatedObjectSettings->storedSecretQueryParameterKeys);

        $keysAndValues = array_map(
            static fn (QueryParameterSettings $queryParameter): array => [$queryParameter->key, $queryParameter->value, $queryParameter->storedKey],
            $geolocatedObjectSettings->queryParameters,
        );
        $this->assertSame(
            [
                ['device_id', 'truck-7', 'device_id'],
                ['api_key', null, 'api_key'],
                ['units', '["metric"]', 'units'],
                ['limit', '12', 'limit'],
            ],
            $keysAndValues,
        );
        $this->assertStringNotContainsString('stored-secret-value', serialize($geolocatedObjectSettings));
    }

    public function testSettingsFromAStoredSimulationObject(): void
    {
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, 5000, 600, null, new DateTimeImmutable('2026-12-06 10:00:00'));
        $geolocatedObject = new GeolocatedObjectDefinition($mapDefinition, 0, 'Demo', null, null, null, null, true);

        $geolocatedObjectSettings = GeolocatedObjectSettings::fromGeolocatedObjectDefinition($mapDefinition, $geolocatedObject);

        $this->assertSame(GeolocationSourceType::Sandbox, $geolocatedObjectSettings->sourceType);
        $this->assertSame([], $geolocatedObjectSettings->queryParameters);
        $this->assertNull($geolocatedObjectSettings->toQueryParameterValues(null));
    }

    public function testEmptyHttpFieldsBecomeNull(): void
    {
        $geolocatedObjectSettings = new GeolocatedObjectSettings();
        $geolocatedObjectSettings->url = '';
        $geolocatedObjectSettings->latitudeJsonPath = '';
        $geolocatedObjectSettings->longitudeJsonPath = '';

        $this->assertNull($geolocatedObjectSettings->getUrlOrNull());
        $this->assertNull($geolocatedObjectSettings->getLatitudeJsonPathOrNull());
        $this->assertNull($geolocatedObjectSettings->getLongitudeJsonPathOrNull());

        $geolocatedObjectSettings->url = 'https://api.example.com';
        $geolocatedObjectSettings->latitudeJsonPath = 'lat';
        $geolocatedObjectSettings->longitudeJsonPath = 'lng';

        $this->assertSame('https://api.example.com', $geolocatedObjectSettings->getUrlOrNull());
        $this->assertSame('lat', $geolocatedObjectSettings->getLatitudeJsonPathOrNull());
        $this->assertSame('lng', $geolocatedObjectSettings->getLongitudeJsonPathOrNull());
    }

    public function testStoredValuesAreShownAsJsonText(): void
    {
        $this->assertSame('truck', QueryParameterSettings::formatStoredValue('truck'));
        $this->assertSame('12', QueryParameterSettings::formatStoredValue(12));
        $this->assertSame('1.5', QueryParameterSettings::formatStoredValue(1.5));
        $this->assertSame('true', QueryParameterSettings::formatStoredValue(true));
        $this->assertSame('null', QueryParameterSettings::formatStoredValue(null));
        $this->assertSame('["é","a/b"]', QueryParameterSettings::formatStoredValue(['é', 'a/b']));
    }

    /**
     * @param list<QueryParameterSettings> $rows
     */
    private function createSettingsWithRows(array $rows): GeolocatedObjectSettings
    {
        $geolocatedObjectSettings = new GeolocatedObjectSettings();
        $geolocatedObjectSettings->queryParameters = $rows;

        return $geolocatedObjectSettings;
    }

    private function createRow(string $key, ?string $value, ?string $storedKey): QueryParameterSettings
    {
        $queryParameter = new QueryParameterSettings();
        $queryParameter->key = $key;
        $queryParameter->value = $value;
        $queryParameter->storedKey = $storedKey;

        return $queryParameter;
    }
}
