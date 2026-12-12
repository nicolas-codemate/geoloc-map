<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\MapConfigurationChangeDescriber;
use PHPUnit\Framework\TestCase;

class MapConfigurationChangeDescriberTest extends TestCase
{
    private const string SECRET_API_KEY = 'secret-api-key-describer-5f2a17';

    private const string NEW_SECRET_API_KEY = 'new-secret-api-key-describer-9c4e03';

    private MapConfigurationChangeDescriber $describer;

    protected function setUp(): void
    {
        $this->describer = new MapConfigurationChangeDescriber();
    }

    public function testIdenticalMapsHaveNoChange(): void
    {
        $this->assertSame([], $this->describer->describeChanges($this->buildPivotMap(), $this->buildPivotMap()));
    }

    public function testSettingsAreDescribedWithTheFormUnitsAndADecimalComma(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(),
            $this->buildPivotMap([
                'default_latitude' => 45.0,
                'default_zoom_level' => 8,
                'refresh_interval' => 60000,
                'last_known_position_max_age' => 60,
            ]),
        );

        $this->assertSame([
            'niveau de zoom par défaut : 12 → 8',
            'latitude du centre par défaut : 48,8575 → 45',
            'intervalle de rafraîchissement : 30 secondes → 60 secondes',
            'dernière position connue affichée pendant : 10 minutes → 1 minute',
        ], $changeDescriptions);
    }

    public function testCustomMessageIsNamedButNeverQuoted(): void
    {
        $storedMap = $this->buildPivotMap();
        $mapWithMessage = $this->buildPivotMap(['custom_message' => 'Code portail 4721']);
        $mapWithOtherMessage = $this->buildPivotMap(['custom_message' => 'Code portail 9934']);

        $this->assertSame(['message personnalisé ajouté'], $this->describer->describeChanges($storedMap, $mapWithMessage));
        $this->assertSame(['message personnalisé retiré'], $this->describer->describeChanges($mapWithMessage, $storedMap));
        $this->assertSame(['message personnalisé modifié'], $this->describer->describeChanges($mapWithMessage, $mapWithOtherMessage));
    }

    public function testRemovedTimeRuleIsCounted(): void
    {
        $mondayRule = ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'];
        $sundayRule = ['days' => ['Sunday'], 'startTime' => 'closed'];

        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['time_ranges' => [$mondayRule, $sundayRule]]),
            $this->buildPivotMap(['time_ranges' => [$mondayRule]]),
        );

        $this->assertSame(['1 règle horaire retirée'], $changeDescriptions);
    }

    public function testAddedAndRemovedTimeRulesAreCountedEachDuplicateApart(): void
    {
        $mondayRule = ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'];
        $sundayRule = ['days' => ['Sunday'], 'startTime' => 'closed'];
        $saturdayRule = ['days' => ['Saturday'], 'startTime' => 'open'];

        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['time_ranges' => [$mondayRule, $mondayRule, $sundayRule]]),
            $this->buildPivotMap(['time_ranges' => [$mondayRule, $saturdayRule, $saturdayRule]]),
        );

        $this->assertSame(['2 règles horaires ajoutées', '2 règles horaires retirées'], $changeDescriptions);
    }

    public function testTimeRulesInAnotherOrderAreDescribedAsAnOrderChange(): void
    {
        $mondayRule = ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'];
        $sundayRule = ['days' => ['Sunday'], 'startTime' => 'closed'];

        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['time_ranges' => [$mondayRule, $sundayRule]]),
            $this->buildPivotMap(['time_ranges' => [$sundayRule, $mondayRule]]),
        );

        $this->assertSame(['ordre des règles horaires modifié'], $changeDescriptions);
    }

    public function testChangedApiKeyNamesTheParameterWithoutItsValue(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['objects' => [$this->buildObject('Van')]]),
            $this->buildPivotMap(['objects' => [$this->buildObject('Van', ['query_params' => ['api_key' => self::NEW_SECRET_API_KEY]])]]),
        );

        $this->assertSame(['objet « Van » : paramètre « api_key » modifié'], $changeDescriptions);
        $this->assertNoLineContains([self::SECRET_API_KEY, self::NEW_SECRET_API_KEY], $changeDescriptions);
    }

    public function testAddedAndRemovedParametersAreNamed(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['objects' => [$this->buildObject('Van')]]),
            $this->buildPivotMap(['objects' => [$this->buildObject('Van', ['query_params' => ['token' => self::NEW_SECRET_API_KEY]])]]),
        );

        $this->assertSame(['objet « Van » : paramètre « token » ajouté, paramètre « api_key » retiré'], $changeDescriptions);
    }

    public function testChangedUrlWithAQueryStringReadsUrlModifiedOnly(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['objects' => [$this->buildObject('Van', ['url' => 'https://api.example.com/van?token=' . self::SECRET_API_KEY])]]),
            $this->buildPivotMap(['objects' => [$this->buildObject('Van', ['url' => 'https://api.example.com/van?token=' . self::NEW_SECRET_API_KEY])]]),
        );

        $this->assertSame(['objet « Van » : URL modifiée'], $changeDescriptions);
        $this->assertNoLineContains([self::SECRET_API_KEY, self::NEW_SECRET_API_KEY, 'api.example.com'], $changeDescriptions);
    }

    public function testEveryChangedFieldOfAnObjectIsListedOnOneLine(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['objects' => [$this->buildObject('Van')]]),
            $this->buildPivotMap(['objects' => [$this->buildObject('Van', [
                'latitude_json_path' => 'position.lat',
                'longitude_json_path' => 'position.lng',
                'enable_sandbox' => true,
            ])]]),
        );

        $this->assertSame(
            ['objet « Van » : chemin de la latitude modifié, chemin de la longitude modifié, type de source modifié'],
            $changeDescriptions,
        );
    }

    public function testObjectsAreMatchedByName(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['objects' => [$this->buildObject('Van'), $this->buildObject('Truck')]]),
            $this->buildPivotMap(['objects' => [$this->buildObject('Van'), $this->buildObject('2024')]]),
        );

        $this->assertSame(['objet « 2024 » ajouté', 'objet « Truck » retiré'], $changeDescriptions);
    }

    public function testObjectsInAnotherOrderAreDescribedAsAnOrderChange(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['objects' => [$this->buildObject('Van'), $this->buildObject('Truck')]]),
            $this->buildPivotMap(['objects' => [$this->buildObject('Truck'), $this->buildObject('Van')]]),
        );

        $this->assertSame(['ordre des objets modifié'], $changeDescriptions);
    }

    public function testParametersInAnotherOrderAreDescribedAsAnOrderChange(): void
    {
        $queryParameters = ['api_key' => self::SECRET_API_KEY, 'format' => 'json'];

        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['objects' => [$this->buildObject('Van', ['query_params' => $queryParameters])]]),
            $this->buildPivotMap(['objects' => [$this->buildObject('Van', ['query_params' => array_reverse($queryParameters)])]]),
        );

        $this->assertSame(['objet « Van » : ordre des paramètres modifié'], $changeDescriptions);
    }

    public function testDifferenceThatNoLineDescribesReadsOtherChange(): void
    {
        $changeDescriptions = $this->describer->describeChanges(
            $this->buildPivotMap(['default_zoom_level' => 12]),
            $this->buildPivotMap(['default_zoom_level' => '12']),
        );

        $this->assertSame(['autre modification'], $changeDescriptions);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function buildPivotMap(array $overrides = []): array
    {
        return array_replace([
            'mapName' => 'delivery_fleet',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 30000,
            'last_known_position_max_age' => 600,
            'time_ranges' => [],
            'objects' => [],
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function buildObject(string $objectName, array $overrides = []): array
    {
        return array_replace([
            'name' => $objectName,
            'url' => 'https://api.example.com/van',
            'query_params' => ['api_key' => self::SECRET_API_KEY],
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
            'enable_sandbox' => false,
        ], $overrides);
    }

    /**
     * @param list<string> $forbiddenTexts
     * @param list<string> $changeDescriptions
     */
    private function assertNoLineContains(array $forbiddenTexts, array $changeDescriptions): void
    {
        foreach ($changeDescriptions as $changeDescription) {
            foreach ($forbiddenTexts as $forbiddenText) {
                $this->assertStringNotContainsString($forbiddenText, $changeDescription);
            }
        }
    }
}
