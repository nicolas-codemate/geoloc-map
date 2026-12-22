<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Model\PivotMessages;
use App\Service\PivotMapConfigurationValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class PivotMapConfigurationValidatorBackupTest extends TestCase
{
    private PivotMapConfigurationValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PivotMapConfigurationValidator(Validation::createValidatorBuilder()->getValidator());
    }

    /**
     * @param array<string, mixed> $overriddenKeys
     *
     * @return array<string, mixed>
     */
    private static function validMapConfiguration(array $overriddenKeys = []): array
    {
        return [
            'mapName' => 'fleet',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'last_known_position_max_age' => 600,
            'time_ranges' => [
                ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'],
            ],
            'objects' => [
                self::validHttpObject(),
            ],
            ...$overriddenKeys,
        ];
    }

    /**
     * @param array<string, mixed> $overriddenKeys
     *
     * @return array<string, mixed>
     */
    private static function validHttpObject(array $overriddenKeys = []): array
    {
        return [
            'name' => 'Van',
            'url' => 'https://example.com/api',
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
            ...$overriddenKeys,
        ];
    }

    public function testTheValuesJsonModeKeepsAreAcceptedAsTheyAreWithOneWarningEach(): void
    {
        $tooLongMapName = str_repeat('a', 256);
        $decodedMapConfigurations = [
            self::validMapConfiguration(['mapName' => 'my car']),
            self::validMapConfiguration(['mapName' => 'Admin']),
            self::validMapConfiguration(['mapName' => '_x']),
            self::validMapConfiguration(['mapName' => $tooLongMapName]),
            self::validMapConfiguration([
                'mapName' => 'values',
                'refresh_interval' => 1500,
                'last_known_position_max_age' => 90,
                'objects' => [self::validHttpObject(['url' => '/api/van'])],
            ]),
        ];

        $result = $this->validator->validateBackup($decodedMapConfigurations);

        $this->assertSame([], $result->errors);
        $this->assertCount(5, $result->normalizedMapConfigurations);
        $this->assertSame(
            ['my car', 'Admin', '_x', $tooLongMapName, 'values'],
            array_column($result->normalizedMapConfigurations, 'mapName'),
        );
        $this->assertSame(1500, $result->normalizedMapConfigurations[4]['refresh_interval']);
        $this->assertSame(90, $result->normalizedMapConfigurations[4]['last_known_position_max_age']);
        $this->assertSame('/api/van', $result->normalizedMapConfigurations[4]['objects'][0]['url']);

        $this->assertSame(
            [
                '1re carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». '
                    . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'my car'),
                '2e carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. '
                    . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'Admin'),
                '3e carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. '
                    . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, '_x'),
                '4e carte du fichier, mapName : Le nom ne peut pas dépasser 255 caractères. '
                    . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, $tooLongMapName),
                "Carte « values » (5e du fichier), refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms) "
                    . PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE,
                "Carte « values » (5e du fichier), last_known_position_max_age : La durée d'affichage de la dernière position connue doit être un nombre entier de minutes. (valeur lue : 90 s) "
                    . PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE,
                'Carte « values » (5e du fichier), objects[0].url : Saisissez une adresse absolue commençant par http:// ou https://. '
                    . PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE,
            ],
            $result->warnings,
        );
    }

    public function testAnObjectWithAKeptUrlIsNotIgnoredAndTheOtherObjectsAreChecked(): void
    {
        $result = $this->validator->validateBackup([
            self::validMapConfiguration([
                'objects' => [
                    self::validHttpObject(['url' => '/api/van']),
                    self::validHttpObject(['name' => 'Truck']),
                ],
            ]),
        ]);

        $this->assertSame([], $result->errors);
        $this->assertCount(2, $result->normalizedMapConfigurations[0]['objects']);
        $this->assertCount(1, $result->warnings);
    }

    /**
     * @param list<mixed> $decodedMapConfigurations
     */
    #[DataProvider('refusedBackupProvider')]
    public function testAnyOtherInvalidValueStillRefusesTheBackupLikeTheImport(array $decodedMapConfigurations): void
    {
        $importResult = $this->validator->validate($decodedMapConfigurations);
        $backupResult = $this->validator->validateBackup($decodedMapConfigurations);

        $this->assertNotSame([], $backupResult->errors);
        $this->assertSame([], $backupResult->normalizedMapConfigurations);
        $this->assertSame($importResult->errors, $backupResult->errors);
    }

    /**
     * @return iterable<string, array{list<mixed>}>
     */
    public static function refusedBackupProvider(): iterable
    {
        yield 'a zoom level that is not a number' => [[self::validMapConfiguration(['default_zoom_level' => 'far'])]];

        yield 'a day that is not recognized' => [[self::validMapConfiguration(['time_ranges' => [['days' => ['Mondy'], 'startTime' => '08:00', 'endTime' => '18:00']]])]];

        yield 'a time slot ending at 24:00' => [[self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '24:00']]])]];

        yield 'a time slot that goes past midnight' => [[self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '22:00', 'endTime' => '06:00']]])]];

        yield 'days that are not a list next to a bound that is not a time' => [[self::validMapConfiguration(['time_ranges' => [['days' => 'Monday', 'startTime' => '25:00', 'endTime' => '18:00']]])]];

        yield 'a start time that is not a string' => [[self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => 8, 'endTime' => '18:00']]])]];

        yield 'time rules that are not a list' => [[self::validMapConfiguration(['time_ranges' => 'always'])]];

        yield 'time rule that is not an object' => [[self::validMapConfiguration(['time_ranges' => ['always']])]];

        yield 'time slots that are not a list' => [[self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'timeSlots' => 'all']]])]];

        yield 'objects that are not a list' => [[self::validMapConfiguration(['objects' => ['name' => 'Van']])]];

        yield 'a custom message that is not a string' => [[self::validMapConfiguration(['custom_message' => 12])]];

        yield 'a custom message that is too long' => [[self::validMapConfiguration(['custom_message' => str_repeat('a', 501)])]];

        yield 'an object without a name' => [[self::validMapConfiguration(['objects' => [self::validHttpObject(['name' => ''])]])]];

        yield 'an object that is not an object' => [[self::validMapConfiguration(['objects' => ['Van']])]];

        yield 'an object with a URL that is not a string' => [[self::validMapConfiguration(['objects' => [self::validHttpObject(['url' => 12])]])]];

        yield 'a refresh interval below the range' => [[self::validMapConfiguration(['refresh_interval' => 500])]];

        yield 'a last known position max age above the range' => [[self::validMapConfiguration(['last_known_position_max_age' => 700_000])]];

        yield 'a refresh interval that is not an integer' => [[self::validMapConfiguration(['refresh_interval' => 1500.5])]];

        yield 'a root that is an object' => [['fleet' => self::validMapConfiguration()]];

        yield 'an empty root' => [[]];

        yield 'a map that is not an object' => [['fleet']];

        yield 'a map name that is not a string' => [[self::validMapConfiguration(['mapName' => 12])]];

        yield 'a map name with a slash' => [[self::validMapConfiguration(['mapName' => 'fleet/north'])]];

        yield 'a map name holding the text %2F' => [[self::validMapConfiguration(['mapName' => 'a%2Fb'])]];

        yield 'a map name that the public route does not serve' => [[self::validMapConfiguration(['mapName' => '..'])]];

        yield 'the same valid name twice' => [[self::validMapConfiguration(), self::validMapConfiguration()]];
    }

    #[DataProvider('duplicatedKeptNamesProvider')]
    public function testAKeptNameUsedTwiceIsRefused(string $firstMapName, string $secondMapName): void
    {
        $result = $this->validator->validateBackup([
            self::validMapConfiguration(['mapName' => $firstMapName]),
            self::validMapConfiguration(['mapName' => $secondMapName]),
        ]);

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('est déjà utilisé par la 1re carte du fichier', $result->errors[0]);
        $this->assertSame([], $result->normalizedMapConfigurations);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function duplicatedKeptNamesProvider(): iterable
    {
        yield 'the same name twice' => ['my car', 'my car'];

        yield 'names that differ by case' => ['my car', 'My Car'];
    }

    public function testAKeptNameUsedTwiceIsWarnedAboutForEachMap(): void
    {
        $result = $this->validator->validateBackup([
            self::validMapConfiguration(['mapName' => 'my car']),
            self::validMapConfiguration(['mapName' => 'my car']),
        ]);

        $this->assertSame(['2e carte du fichier, mapName : le nom « my car » est déjà utilisé par la 1re carte du fichier.'], $result->errors);
        $this->assertSame(
            [
                '1re carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». '
                    . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'my car'),
                '2e carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». '
                    . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'my car'),
            ],
            $result->warnings,
        );
    }

    public function testAnAbsentValueIsWarnedAboutLikeTheImportDoes(): void
    {
        $decodedMapConfigurations = [['mapName' => 'fleet']];

        $importResult = $this->validator->validate($decodedMapConfigurations);
        $backupResult = $this->validator->validateBackup($decodedMapConfigurations);

        $this->assertNotSame([], $importResult->warnings);
        $this->assertSame([], $backupResult->errors);
        $this->assertSame($importResult->warnings, $backupResult->warnings);
        $this->assertSame($importResult->normalizedMapConfigurations, $backupResult->normalizedMapConfigurations);
    }

    public function testAValidFileGivesTheSameResultAsTheImport(): void
    {
        $decodedMapConfigurations = [self::validMapConfiguration()];

        $this->assertEquals($this->validator->validate($decodedMapConfigurations), $this->validator->validateBackup($decodedMapConfigurations));
    }

    public function testTheImportStillRefusesTheFourKeptValues(): void
    {
        $decodedMapConfigurations = [
            self::validMapConfiguration(['mapName' => 'my car']),
            self::validMapConfiguration(['mapName' => 'values', 'refresh_interval' => 1500]),
            self::validMapConfiguration(['mapName' => 'values_two', 'last_known_position_max_age' => 90]),
            self::validMapConfiguration(['mapName' => 'values_three', 'objects' => [self::validHttpObject(['url' => '/api/van'])]]),
        ];

        $result = $this->validator->validate($decodedMapConfigurations);

        $this->assertCount(4, $result->errors);
        $this->assertSame([], $result->normalizedMapConfigurations);
    }
}
