<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\PivotKeptValueContext;
use App\Model\PivotMessages;
use App\Service\PivotMapConfigurationValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class PivotMapConfigurationValidatorTest extends TestCase
{
    private const string SECRET_MARKER = 'secret-marker-7d3e91';

    private PivotMapConfigurationValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PivotMapConfigurationValidator(Validation::createValidatorBuilder()->getValidator());
    }

    /**
     * @param array<string, mixed> $overriddenKeys
     * @return array<string, mixed>
     */
    private static function validMapConfiguration(array $overriddenKeys = []): array
    {
        return [
            'mapName' => 'my_car',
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
     * @return array<string, mixed>
     */
    private static function validHttpObject(array $overriddenKeys = []): array
    {
        return [
            'name' => 'My Vehicle',
            'url' => 'https://example.com/api',
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
            ...$overriddenKeys,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mapConfigurationWithTimeRule(mixed $timeRule): array
    {
        return self::validMapConfiguration(['time_ranges' => [$timeRule]]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function mapConfigurationWithObject(mixed $object): array
    {
        return self::validMapConfiguration(['objects' => [$object]]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function refusedRootProvider(): iterable
    {
        $notAListMessage = 'fichier : La racine du fichier doit être un tableau de cartes.';

        yield 'string' => ['my_car', $notAListMessage];
        yield 'number' => [12, $notAListMessage];
        yield 'null' => [null, $notAListMessage];
        yield 'single map instead of a list' => [self::validMapConfiguration(), $notAListMessage];
        yield 'empty list, or empty object once decoded' => [[], 'fichier : Le fichier ne contient aucune carte.'];
    }

    #[DataProvider('refusedRootProvider')]
    public function testRefusedRootStopsTheValidation(mixed $decodedMapConfigurations, string $expectedError): void
    {
        $result = $this->validator->validate($decodedMapConfigurations);

        $this->assertSame([$expectedError], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame([], $result->normalizedMapConfigurations);
    }

    /**
     * @return iterable<string, array{list<mixed>, list<string>}>
     */
    public static function refusedMapConfigurationProvider(): iterable
    {
        $reservedMessage = 'Ce nom est réservé : choisissez-en un autre.';

        yield 'unknown day, located in the second map' => [
            [
                self::validMapConfiguration(['mapName' => 'company_fleet']),
                self::mapConfigurationWithTimeRule(['days' => ['Monday', 'Tuesday', 'Mondy'], 'startTime' => '08:00', 'endTime' => '18:00']),
            ],
            ['Carte « my_car » (2e du fichier), time_ranges[0].days[2] : « Mondy » n\'est pas un jour reconnu.'],
        ];
        yield 'annual date that does not exist' => [
            [self::mapConfigurationWithTimeRule(['days' => ['02-30'], 'startTime' => 'closed'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].days[0] : La date annuelle « 02-30 » n\'existe pas.'],
        ];
        yield 'reserved name admin' => [
            [self::validMapConfiguration(['mapName' => 'admin'])],
            ['1re carte du fichier, mapName : ' . $reservedMessage],
        ];
        yield 'reserved name starting with an underscore' => [
            [self::validMapConfiguration(['mapName' => '_x'])],
            ['1re carte du fichier, mapName : ' . $reservedMessage],
        ];
        yield 'malformed name' => [
            [self::validMapConfiguration(['mapName' => 'my car'])],
            ['1re carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ».'],
        ];
        yield 'missing name' => [
            [self::validMapConfiguration(['mapName' => null])],
            ['1re carte du fichier, mapName : Le nom de la carte est obligatoire.'],
        ];
        yield 'duplicated name ignoring case' => [
            [self::validMapConfiguration(['mapName' => 'Car']), self::validMapConfiguration(['mapName' => 'car'])],
            ['Carte « car » (2e du fichier), mapName : le nom « car » est déjà utilisé par la 1re carte du fichier.'],
        ];
        yield 'missing name falls back to the rank of the map' => [
            [self::validMapConfiguration(['mapName' => null, 'default_latitude' => 95])],
            ['1re carte du fichier, mapName : Le nom de la carte est obligatoire.', '1re carte du fichier, default_latitude : La latitude doit être comprise entre -90 et 90.'],
        ];
        yield 'invalid name never appears in the label of the third map' => [
            [
                self::validMapConfiguration(['mapName' => 'one']),
                self::validMapConfiguration(['mapName' => 'two']),
                self::validMapConfiguration(['mapName' => 'my car', 'default_zoom_level' => 20]),
            ],
            [
                '3e carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ».',
                '3e carte du fichier, default_zoom_level : Le niveau de zoom doit être compris entre 0 et 19.',
            ],
        ];
        yield 'invalid names are not compared for duplicates' => [
            [self::validMapConfiguration(['mapName' => 'admin']), self::validMapConfiguration(['mapName' => 'admin'])],
            ['1re carte du fichier, mapName : ' . $reservedMessage, '2e carte du fichier, mapName : ' . $reservedMessage],
        ];
        yield 'zoom level out of range' => [
            [self::validMapConfiguration(['default_zoom_level' => 20])],
            ['Carte « my_car » (1re du fichier), default_zoom_level : Le niveau de zoom doit être compris entre 0 et 19.'],
        ];
        yield 'refresh interval not a whole number of seconds' => [
            [self::validMapConfiguration(['refresh_interval' => 5500])],
            ['Carte « my_car » (1re du fichier), refresh_interval : L\'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 5500 ms)'],
        ];
        yield 'refresh interval out of range' => [
            [self::validMapConfiguration(['refresh_interval' => 999])],
            ['Carte « my_car » (1re du fichier), refresh_interval : L\'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes. (valeur lue : 999 ms)'],
        ];
        yield 'refresh interval given as a string' => [
            [self::validMapConfiguration(['refresh_interval' => '5000'])],
            ['Carte « my_car » (1re du fichier), refresh_interval : L\'intervalle de rafraîchissement doit être un nombre entier de secondes.'],
        ];
        yield 'last known position duration not a whole number of minutes' => [
            [self::validMapConfiguration(['last_known_position_max_age' => 90])],
            ['Carte « my_car » (1re du fichier), last_known_position_max_age : La durée d\'affichage de la dernière position connue doit être un nombre entier de minutes. (valeur lue : 90 s)'],
        ];
        yield 'last known position duration negative' => [
            [self::validMapConfiguration(['last_known_position_max_age' => -60])],
            ['Carte « my_car » (1re du fichier), last_known_position_max_age : La durée d\'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes. (valeur lue : -60 s)'],
        ];
        yield 'last known position duration above seven days' => [
            [self::validMapConfiguration(['last_known_position_max_age' => 604_860])],
            ['Carte « my_car » (1re du fichier), last_known_position_max_age : La durée d\'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes. (valeur lue : 604860 s)'],
        ];
        yield 'last known position duration with decimals' => [
            [self::validMapConfiguration(['last_known_position_max_age' => 1.5])],
            ['Carte « my_car » (1re du fichier), last_known_position_max_age : La durée d\'affichage de la dernière position connue doit être un nombre entier de minutes.'],
        ];
        yield 'last known position duration given as a string' => [
            [self::validMapConfiguration(['last_known_position_max_age' => '600'])],
            ['Carte « my_car » (1re du fichier), last_known_position_max_age : La durée d\'affichage de la dernière position connue doit être un nombre entier de minutes.'],
        ];
        yield 'latitude out of range' => [
            [self::validMapConfiguration(['default_latitude' => 95])],
            ['Carte « my_car » (1re du fichier), default_latitude : La latitude doit être comprise entre -90 et 90.'],
        ];
        yield 'latitude too large for a double' => [
            [self::validMapConfiguration(['default_latitude' => INF])],
            ['Carte « my_car » (1re du fichier), default_latitude : La latitude doit être comprise entre -90 et 90.'],
        ];
        yield 'longitude given as a string' => [
            [self::validMapConfiguration(['default_longitude' => '2.35'])],
            ['Carte « my_car » (1re du fichier), default_longitude : La longitude doit être un nombre.'],
        ];
        yield 'custom message too long' => [
            [self::validMapConfiguration(['custom_message' => str_repeat('é', 501)])],
            ['Carte « my_car » (1re du fichier), custom_message : Le message ne peut pas dépasser 500 caractères.'],
        ];
        yield 'overnight legacy time range' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Friday'], 'startTime' => '22:00', 'endTime' => '06:00'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0] : Le créneau de 22:00 à 06:00 passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 22:00 à 23:59 et de 00:00 à 06:00.'],
        ];
        yield 'overnight legacy time range starting at the last minute' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Friday'], 'startTime' => '23:59', 'endTime' => '06:00'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0] : Le créneau de 23:59 à 06:00 passe minuit, ce qui n\'est pas possible. Saisissez un créneau de 00:00 à 06:00.'],
        ];
        yield 'end of day written 24:00' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '24:00'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0] : L\'heure « 24:00 » doit être au format HH:MM, de 00:00 à 23:59.'],
        ];
        yield 'time written 18h00' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18h00'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0] : L\'heure « 18h00 » doit être au format HH:MM, de 00:00 à 23:59.'],
        ];
        yield 'two times that are not valid in one slot' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => '8:00', 'endTime' => '24:00'])],
            [
                'Carte « my_car » (1re du fichier), time_ranges[0] : L\'heure « 8:00 » doit être au format HH:MM, de 00:00 à 23:59.',
                'Carte « my_car » (1re du fichier), time_ranges[0] : L\'heure « 24:00 » doit être au format HH:MM, de 00:00 à 23:59.',
            ],
        ];
        yield 'capitalized keyword' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => 'Open', 'endTime' => '18:00'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0] : L\'heure « Open » doit être au format HH:MM, de 00:00 à 23:59.'],
        ];
        yield 'empty days' => [
            [self::mapConfigurationWithTimeRule(['days' => [], 'startTime' => 'closed'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].days : Choisissez au moins un jour pour cette règle.'],
        ];
        yield 'missing days' => [
            [self::mapConfigurationWithTimeRule(['startTime' => 'closed'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].days : Choisissez au moins un jour pour cette règle.'],
        ];
        yield 'overlapping time slots' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '11:00', 'endTime' => '14:00'],
            ]])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots : Les créneaux de 08:00 à 12:00 et de 11:00 à 14:00 se chevauchent : les heures de début et de fin sont incluses dans un créneau.'],
        ];
        yield 'overnight time slot among several' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '22:00', 'endTime' => '06:00'],
            ]])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots[1] : Le créneau de 22:00 à 06:00 passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 22:00 à 23:59 et de 00:00 à 06:00.'],
        ];
        yield 'empty time slots' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => []])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots : Ajoutez au moins un créneau horaire.'],
        ];
        yield 'time slot without end' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00']]])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots[0] : Chaque créneau a besoin d\'un début et d\'une fin.'],
        ];
        yield 'object without name' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['name' => null]))],
            ['Carte « my_car » (1re du fichier), objects[0].name : Le nom de l\'objet est obligatoire.'],
        ];
        yield 'duplicated object name ignoring case' => [
            [self::validMapConfiguration(['objects' => [self::validHttpObject(['name' => 'Truck']), self::validHttpObject(['name' => 'truck'])]])],
            ['Carte « my_car » (1re du fichier), objects[1].name : le nom « truck » est déjà utilisé par objects[0].'],
        ];
        yield 'http object without url' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['url' => null]))],
            ['Carte « my_car » (1re du fichier), objects[0].url : L\'URL est obligatoire pour une source HTTP.'],
        ];
        yield 'http object with a relative url' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['url' => '/position']))],
            ['Carte « my_car » (1re du fichier), objects[0].url : Saisissez une adresse absolue commençant par http:// ou https://.'],
        ];
        yield 'http object without paths' => [
            [self::mapConfigurationWithObject(['name' => 'My Vehicle', 'url' => 'https://example.com/api', 'enable_sandbox' => false])],
            [
                'Carte « my_car » (1re du fichier), objects[0].latitude_json_path : Le chemin est obligatoire pour une source HTTP.',
                'Carte « my_car » (1re du fichier), objects[0].longitude_json_path : Le chemin est obligatoire pour une source HTTP.',
            ],
        ];
        yield 'enable_sandbox that is not a boolean' => [
            [self::mapConfigurationWithObject(['name' => 'Demo', 'enable_sandbox' => 'yes'])],
            ['Carte « my_car » (1re du fichier), objects[0].enable_sandbox : le mode simulation doit valoir true ou false.'],
        ];
        yield 'sandbox object with a url that is not a string' => [
            [self::mapConfigurationWithObject(['name' => 'Demo', 'enable_sandbox' => true, 'url' => ['https://example.com'], 'latitude_json_path' => 779])],
            [
                'Carte « my_car » (1re du fichier), objects[0].url : L\'URL doit être une chaîne de caractères.',
                'Carte « my_car » (1re du fichier), objects[0].latitude_json_path : Le chemin doit être une chaîne de caractères.',
            ],
        ];
        yield 'query_params that is not an object' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['query_params' => 'device_id=1']))],
            ['Carte « my_car » (1re du fichier), objects[0].query_params : les paramètres doivent être un objet JSON.'],
        ];
        yield 'query parameter too large for a double' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['query_params' => ['radius' => INF]]))],
            ['Carte « my_car » (1re du fichier), objects[0].query_params.radius : la valeur contient un nombre trop grand pour être enregistré.'],
        ];
        yield 'non-finite number nested deep in query_params' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['query_params' => ['filter' => ['area' => [1.5, -INF]]]]))],
            ['Carte « my_car » (1re du fichier), objects[0].query_params.filter : la valeur contient un nombre trop grand pour être enregistré.'],
        ];
        yield 'empty query parameter key' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['query_params' => ['' => 'x']]))],
            ['Carte « my_car » (1re du fichier), objects[0].query_params : La clé du paramètre est obligatoire.'],
        ];
    }

    /**
     * @return iterable<string, array{list<mixed>, list<string>}>
     */
    public static function wrongTypeProvider(): iterable
    {
        yield 'refresh interval given as a list' => [
            [self::validMapConfiguration(['refresh_interval' => [5000]])],
            ['Carte « my_car » (1re du fichier), refresh_interval : L\'intervalle de rafraîchissement doit être un nombre entier de secondes.'],
        ];
        yield 'zoom level with decimals' => [
            [self::validMapConfiguration(['default_zoom_level' => 12.5])],
            ['Carte « my_car » (1re du fichier), default_zoom_level : Le niveau de zoom doit être un nombre entier.'],
        ];
        yield 'map name given as a number' => [
            [self::validMapConfiguration(['mapName' => 12])],
            ['1re carte du fichier, mapName : Le nom de la carte doit être une chaîne de caractères.'],
        ];
        yield 'map name given as an empty list' => [
            [self::validMapConfiguration(['mapName' => []])],
            ['1re carte du fichier, mapName : Le nom de la carte est obligatoire.'],
        ];
        yield 'map name given as a list' => [
            [self::validMapConfiguration(['mapName' => ['my_car']])],
            ['1re carte du fichier, mapName : Le nom de la carte doit être une chaîne de caractères.'],
        ];
        yield 'object name given as an empty list' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['name' => []]))],
            ['Carte « my_car » (1re du fichier), objects[0].name : Le nom de l\'objet est obligatoire.'],
        ];
        yield 'object name given as a list' => [
            [self::mapConfigurationWithObject(self::validHttpObject(['name' => ['Truck']]))],
            ['Carte « my_car » (1re du fichier), objects[0].name : Le nom de l\'objet doit être une chaîne de caractères.'],
        ];
        yield 'custom message given as a list' => [
            [self::validMapConfiguration(['custom_message' => ['Véhicule non disponible']])],
            ['Carte « my_car » (1re du fichier), custom_message : Le message doit être une chaîne de caractères.'],
        ];
        yield 'days given as a string' => [
            [self::mapConfigurationWithTimeRule(['days' => 'Monday', 'startTime' => 'closed'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].days : Les jours doivent être une liste.'],
        ];
        yield 'days given as an object' => [
            [self::mapConfigurationWithTimeRule(['days' => ['first' => 'Monday'], 'startTime' => 'closed'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].days : Les jours doivent être une liste.'],
        ];
        yield 'days given as a string next to a time that is not valid' => [
            [self::mapConfigurationWithTimeRule(['days' => 'Monday', 'startTime' => '25:00', 'endTime' => '18:00'])],
            [
                'Carte « my_car » (1re du fichier), time_ranges[0].days : Les jours doivent être une liste.',
                'Carte « my_car » (1re du fichier), time_ranges[0] : L\'heure « 25:00 » doit être au format HH:MM, de 00:00 à 23:59.',
            ],
        ];
        yield 'day given as a number' => [
            [self::mapConfigurationWithTimeRule(['days' => [1], 'startTime' => 'closed'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].days[0] : Chaque jour doit être une chaîne de caractères.'],
        ];
        yield 'start time given as a number' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => 800, 'endTime' => '18:00'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].startTime : l\'heure doit être une chaîne de caractères au format HH:MM.'],
        ];
        yield 'time slots given as a string' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => 'x'])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots : les créneaux doivent être une liste.'],
        ];
        yield 'time slots set to null' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => null])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots : les créneaux doivent être une liste.'],
        ];
        yield 'time slot bound given as a number' => [
            [self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => 12]]])],
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots[0] : Chaque créneau a besoin d\'un début et d\'une fin.'],
        ];
        yield 'time_ranges given as a string' => [
            [self::validMapConfiguration(['time_ranges' => 'always'])],
            ['Carte « my_car » (1re du fichier), time_ranges : les règles horaires doivent être une liste.'],
        ];
        yield 'time range given as a string' => [
            [self::mapConfigurationWithTimeRule('Monday')],
            ['Carte « my_car » (1re du fichier), time_ranges[0] : la règle horaire doit être un objet JSON.'],
        ];
        yield 'objects given as a string' => [
            [self::validMapConfiguration(['objects' => 'x'])],
            ['Carte « my_car » (1re du fichier), objects : les objets doivent être une liste.'],
        ];
        yield 'object given as a string' => [
            [self::mapConfigurationWithObject('My Vehicle')],
            ['Carte « my_car » (1re du fichier), objects[0] : l\'objet géolocalisé doit être un objet JSON.'],
        ];
        yield 'map given as null before a valid map' => [
            [null, self::validMapConfiguration()],
            ['1re carte du fichier : la carte doit être un objet JSON.'],
        ];
        yield 'map given as a list' => [
            [['my_car', 48.8575]],
            ['1re carte du fichier : la carte doit être un objet JSON.'],
        ];
    }

    /**
     * @param list<mixed>  $decodedMapConfigurations
     * @param list<string> $expectedErrors
     */
    #[DataProvider('refusedMapConfigurationProvider')]
    #[DataProvider('wrongTypeProvider')]
    public function testInvalidValueIsALocatedErrorThatRefusesEveryMap(array $decodedMapConfigurations, array $expectedErrors): void
    {
        $result = $this->validator->validate($decodedMapConfigurations);

        $this->assertSame($expectedErrors, $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame([], $result->normalizedMapConfigurations);
    }

    public function testSameObjectNameInTwoMapsIsAccepted(): void
    {
        $result = $this->validator->validate([self::validMapConfiguration(), self::validMapConfiguration(['mapName' => 'company_fleet'])]);

        $this->assertSame([], $result->errors);
        $this->assertCount(2, $result->normalizedMapConfigurations);
    }

    public function testEveryErrorOfEveryMapIsCollectedInOneCall(): void
    {
        $result = $this->validator->validate([
            self::validMapConfiguration([
                'default_zoom_level' => 20,
                'time_ranges' => [['days' => ['Mondy', 'Tuesday', 'Wensday']]],
            ]),
            self::validMapConfiguration([
                'mapName' => 'company_fleet',
                'objects' => [self::validHttpObject(['name' => 'Vehicle 1']), self::validHttpObject(['name' => 2])],
            ]),
            self::validMapConfiguration(['mapName' => 'demo_sandbox']),
        ]);

        $this->assertSame([
            'Carte « my_car » (1re du fichier), default_zoom_level : Le niveau de zoom doit être compris entre 0 et 19.',
            'Carte « my_car » (1re du fichier), time_ranges[0].days[0] : « Mondy » n\'est pas un jour reconnu.',
            'Carte « my_car » (1re du fichier), time_ranges[0].days[2] : « Wensday » n\'est pas un jour reconnu.',
            'Carte « company_fleet » (2e du fichier), objects[1].name : Le nom de l\'objet doit être une chaîne de caractères.',
        ], $result->errors);
        $this->assertSame(['Carte « my_car » (1re du fichier), time_ranges[0] : aucun créneau, le créneau par défaut de 00:00 à 23:59 est appliqué.'], $result->warnings);
        $this->assertSame([], $result->normalizedMapConfigurations);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, array<string, mixed>}>
     */
    public static function warnedMapConfigurationProvider(): iterable
    {
        $timeRule = ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'];

        yield 'every map default' => [
            ['mapName' => 'bare_map'],
            [
                'Carte « bare_map » (1re du fichier), default_latitude : valeur absente, la valeur par défaut 0 est appliquée.',
                'Carte « bare_map » (1re du fichier), default_longitude : valeur absente, la valeur par défaut 0 est appliquée.',
                'Carte « bare_map » (1re du fichier), default_zoom_level : valeur absente, la valeur par défaut 12 est appliquée.',
                'Carte « bare_map » (1re du fichier), refresh_interval : valeur absente, la valeur par défaut 5000 ms est appliquée.',
                'Carte « bare_map » (1re du fichier), last_known_position_max_age : valeur absente, la valeur par défaut 600 s est appliquée.',
                'Carte « bare_map » (1re du fichier), objects : valeur absente, la carte est importée sans objet.',
            ],
            [
                'mapName' => 'bare_map',
                'default_latitude' => 0.0,
                'default_longitude' => 0.0,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'last_known_position_max_age' => 600,
                'objects' => [],
            ],
        ];
        yield 'null values count as missing' => [
            self::validMapConfiguration(['default_zoom_level' => null, 'custom_message' => null, 'time_ranges' => null, 'objects' => null]),
            [
                'Carte « my_car » (1re du fichier), default_zoom_level : valeur absente, la valeur par défaut 12 est appliquée.',
                'Carte « my_car » (1re du fichier), objects : valeur absente, la carte est importée sans objet.',
            ],
            [
                'mapName' => 'my_car',
                'default_latitude' => 48.8575,
                'default_longitude' => 2.3514,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'last_known_position_max_age' => 600,
                'objects' => [],
            ],
        ];
        yield 'start and end keys of the old example file' => [
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'start' => '08:00', 'end' => '18:00']),
            [
                'Carte « my_car » (1re du fichier), time_ranges[0] : les clés « start » et « end » sont ignorées : utilisez « startTime » et « endTime » (erreur d\'une ancienne version du fichier d\'exemple).',
                'Carte « my_car » (1re du fichier), time_ranges[0] : aucun créneau, le créneau par défaut de 00:00 à 23:59 est appliqué.',
            ],
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => '00:00', 'endTime' => '23:59']),
        ];
        yield 'missing end time' => [
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => '08:00']),
            ['Carte « my_car » (1re du fichier), time_ranges[0].endTime : valeur absente, la valeur par défaut 23:59 est appliquée.'],
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '23:59']),
        ];
        yield 'missing start time' => [
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'endTime' => '18:00']),
            ['Carte « my_car » (1re du fichier), time_ranges[0].startTime : valeur absente, la valeur par défaut 00:00 est appliquée.'],
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'endTime' => '18:00', 'startTime' => '00:00']),
        ];
        yield 'unknown key of a map' => [
            self::validMapConfiguration(['color' => 'red']),
            ['Carte « my_car » (1re du fichier) : la clé « color » est inconnue et sera ignorée.'],
            self::validMapConfiguration(),
        ];
        yield 'unknown key of a time range' => [
            self::mapConfigurationWithTimeRule([...$timeRule, 'label' => 'Semaine']),
            ['Carte « my_car » (1re du fichier), time_ranges[0] : la clé « label » est inconnue et sera ignorée.'],
            self::mapConfigurationWithTimeRule($timeRule),
        ];
        yield 'unknown key of a time slot' => [
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00', 'note' => 'matin'],
                ['startTime' => '14:00', 'endTime' => '18:00'],
            ]]),
            ['Carte « my_car » (1re du fichier), time_ranges[0].timeSlots[0] : la clé « note » est inconnue et sera ignorée.'],
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '14:00', 'endTime' => '18:00'],
            ]]),
        ];
        yield 'unknown key of an object' => [
            self::mapConfigurationWithObject(self::validHttpObject(['icon' => 'truck'])),
            ['Carte « my_car » (1re du fichier), objects[0] : la clé « icon » est inconnue et sera ignorée.'],
            self::validMapConfiguration(),
        ];
        yield 'time slots next to startTime and endTime' => [
            self::mapConfigurationWithTimeRule([
                'days' => ['Monday'],
                'startTime' => 'closed',
                'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00']],
            ]),
            ['Carte « my_car » (1re du fichier), time_ranges[0] : les clés « startTime » et « endTime » sont ignorées à côté de « timeSlots ».'],
            self::mapConfigurationWithTimeRule(['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00']]]),
        ];
        yield 'end time next to a keyword' => [
            self::mapConfigurationWithTimeRule(['days' => ['Saturday'], 'startTime' => 'closed', 'endTime' => '18:00']),
            ['Carte « my_car » (1re du fichier), time_ranges[0].endTime : la clé « endTime » est ignorée pour une règle « closed ».'],
            self::mapConfigurationWithTimeRule(['days' => ['Saturday'], 'startTime' => 'closed']),
        ];
    }

    /**
     * @param array<string, mixed> $mapConfiguration
     * @param list<string>         $expectedWarnings
     * @param array<string, mixed> $expectedNormalizedMapConfiguration
     */
    #[DataProvider('warnedMapConfigurationProvider')]
    public function testDefaultAppliedOrKeyIgnoredIsAWarningAndTheMapIsNormalized(
        array $mapConfiguration,
        array $expectedWarnings,
        array $expectedNormalizedMapConfiguration,
    ): void {
        $result = $this->validator->validate([$mapConfiguration]);

        $this->assertSame([], $result->errors);
        $this->assertSame($expectedWarnings, $result->warnings);
        $this->assertEquals([$expectedNormalizedMapConfiguration], $result->normalizedMapConfigurations);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function acceptedLastKnownPositionMaxAgeProvider(): iterable
    {
        yield 'zero removes the marker at the first failure' => [0];
        yield 'one minute' => [60];
        yield 'seven days' => [604_800];
    }

    #[DataProvider('acceptedLastKnownPositionMaxAgeProvider')]
    public function testLastKnownPositionMaxAgeBoundsAreAccepted(int $lastKnownPositionMaxAge): void
    {
        $mapConfiguration = self::validMapConfiguration(['last_known_position_max_age' => $lastKnownPositionMaxAge]);

        $result = $this->validator->validate([$mapConfiguration]);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame([$mapConfiguration], $result->normalizedMapConfigurations);
    }

    public function testOptionalValuesNeedNeitherAValueNorAWarning(): void
    {
        $sandboxObject = ['name' => 'Demo', 'enable_sandbox' => true];
        $mapConfiguration = [
            'mapName' => 'my_car',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'last_known_position_max_age' => 600,
            'custom_message' => '',
            'objects' => [
                $sandboxObject,
                self::validHttpObject(['query_params' => [], 'enable_sandbox' => null]),
            ],
        ];

        $result = $this->validator->validate([$mapConfiguration]);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame(
            [[...$mapConfiguration, 'objects' => [$sandboxObject, self::validHttpObject()]]],
            $result->normalizedMapConfigurations,
        );
    }

    public function testKeywordRulesAreAccepted(): void
    {
        $mapConfiguration = self::validMapConfiguration(['time_ranges' => [
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
            ['days' => ['Saturday', '12-24', '2026-12-31'], 'startTime' => 'open'],
        ]]);

        $result = $this->validator->validate([$mapConfiguration]);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame([$mapConfiguration], $result->normalizedMapConfigurations);
    }

    public function testNoMessagePrintsAUrlNorAQueryParameterValue(): void
    {
        $result = $this->validator->validate([
            self::validMapConfiguration(['objects' => [
                self::validHttpObject([
                    'url' => 'not-an-url-' . self::SECRET_MARKER,
                    'query_params' => ['api_key' => self::SECRET_MARKER, 'radius' => INF, '' => self::SECRET_MARKER],
                    'latitude_json_path' => null,
                    'unknown' => self::SECRET_MARKER,
                ]),
                self::validHttpObject([
                    'name' => 'Sandbox',
                    'enable_sandbox' => self::SECRET_MARKER,
                    'url' => 'https://' . self::SECRET_MARKER . '.example.com/api',
                ]),
            ]]),
        ]);

        $this->assertCount(5, $result->errors);
        $this->assertCount(1, $result->warnings);
        foreach ([...$result->errors, ...$result->warnings] as $message) {
            $this->assertStringNotContainsString(self::SECRET_MARKER, $message);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exampleFileProvider(): iterable
    {
        yield 'test fixture' => ['tests/Fixtures/geoloc_test.json'];
        yield 'geoloc.example.json' => ['geoloc.example.json'];
        yield 'GEOLOC_OBJECTS.example.json' => ['GEOLOC_OBJECTS.example.json'];
    }

    #[DataProvider('exampleFileProvider')]
    public function testExampleFileIsAcceptedUnchangedWithoutErrorNorWarning(string $exampleFileRelativePath): void
    {
        $exampleFileContent = file_get_contents(dirname(__DIR__, 3) . '/' . $exampleFileRelativePath);
        $this->assertIsString($exampleFileContent);
        $decodedMapConfigurations = json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);

        $result = $this->validator->validate($decodedMapConfigurations);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame($decodedMapConfigurations, $result->normalizedMapConfigurations);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>}>
     */
    public static function tolerantMapReadingProvider(): iterable
    {
        yield 'a valid map is read as it is, without a warning' => [
            self::validMapConfiguration(),
            self::validMapConfiguration(),
            [],
        ];

        yield 'absent values are the defaults, without a warning' => [
            ['mapName' => 'my_car'],
            [
                'mapName' => 'my_car',
                'default_latitude' => 0.0,
                'default_longitude' => 0.0,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'last_known_position_max_age' => 600,
                'objects' => [],
            ],
            [],
        ];

        yield 'values of a wrong type are the defaults, one warning each' => [
            self::validMapConfiguration([
                'default_latitude' => '48.8575',
                'default_longitude' => 181,
                'default_zoom_level' => 'twelve',
                'refresh_interval' => '5000',
                'last_known_position_max_age' => -1,
            ]),
            [
                'default_latitude' => 0.0,
                'default_longitude' => 0.0,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'last_known_position_max_age' => 600,
            ],
            [
                'Carte « my_car », default_latitude : La latitude doit être un nombre. La valeur par défaut 0 est appliquée.',
                'Carte « my_car », default_longitude : La longitude doit être comprise entre -180 et 180. La valeur par défaut 0 est appliquée.',
                'Carte « my_car », default_zoom_level : Le niveau de zoom doit être un nombre entier. La valeur par défaut 12 est appliquée.',
                "Carte « my_car », refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. La valeur par défaut 5000 ms est appliquée.",
                "Carte « my_car », last_known_position_max_age : La durée d'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes. (valeur lue : -1 s) La valeur par défaut 600 s est appliquée.",
            ],
        ];

        yield 'a zoom level above the maximum is lowered to the maximum' => [
            self::validMapConfiguration(['default_zoom_level' => 20]),
            ['default_zoom_level' => 19],
            ['Carte « my_car », default_zoom_level : Le niveau de zoom doit être compris entre 0 et 19. Le niveau de zoom 19 est appliqué.'],
        ];

        yield 'a zoom level below the minimum is the default' => [
            self::validMapConfiguration(['default_zoom_level' => -1]),
            ['default_zoom_level' => 12],
            ['Carte « my_car », default_zoom_level : Le niveau de zoom doit être compris entre 0 et 19. La valeur par défaut 12 est appliquée.'],
        ];

        yield 'a refresh interval that is not a whole number of seconds is kept' => [
            self::validMapConfiguration(['refresh_interval' => 1500]),
            ['refresh_interval' => 1500],
            ["Carte « my_car », refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms) La valeur est conservée en mode json, mais l'import la refuse."],
        ];

        yield 'a last known position age that is not a whole number of minutes is kept' => [
            self::validMapConfiguration(['last_known_position_max_age' => 90]),
            ['last_known_position_max_age' => 90],
            ["Carte « my_car », last_known_position_max_age : La durée d'affichage de la dernière position connue doit être un nombre entier de minutes. (valeur lue : 90 s) La valeur est conservée en mode json, mais l'import la refuse."],
        ];

        yield 'a custom message that is not a string is dropped' => [
            self::validMapConfiguration(['custom_message' => ['not', 'a', 'string']]),
            ['mapName' => 'my_car'],
            ['Carte « my_car », custom_message : Le message doit être une chaîne de caractères. Le message par défaut est appliqué.'],
        ];

        yield 'an unknown key of the map is reported' => [
            self::validMapConfiguration(['label' => 'x']),
            ['mapName' => 'my_car'],
            ['Carte « my_car » : la clé « label » est inconnue et sera ignorée.'],
        ];

        yield 'time ranges that are not a list are dropped' => [
            self::validMapConfiguration(['time_ranges' => 'always']),
            ['time_ranges' => []],
            ['Carte « my_car », time_ranges : les règles horaires doivent être une liste. Les règles horaires sont ignorées.'],
        ];

        yield 'objects that are not a list are dropped' => [
            self::validMapConfiguration(['objects' => 'car']),
            ['objects' => []],
            ['Carte « my_car », objects : les objets doivent être une liste. Les objets sont ignorés.'],
        ];

        yield 'an unknown day is dropped and the others are kept' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday', 'Mondy'], 'startTime' => 'closed']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
            ["Carte « my_car », time_ranges[0].days[1] : « Mondy » n'est pas un jour reconnu. Le jour est ignoré."],
        ];

        yield 'a rule without a valid day is dropped and leaves a hole' => [
            self::validMapConfiguration(['time_ranges' => [
                ['days' => ['Mondy'], 'startTime' => 'closed'],
                ['days' => ['Tuesday'], 'startTime' => 'open'],
            ]]),
            ['time_ranges' => [1 => ['days' => ['Tuesday'], 'startTime' => 'open']]],
            [
                "Carte « my_car », time_ranges[0].days[0] : « Mondy » n'est pas un jour reconnu. Le jour est ignoré.",
                'Carte « my_car », time_ranges[0].days : Choisissez au moins un jour pour cette règle. La règle est ignorée.',
            ],
        ];

        yield 'a rule without days is dropped' => [
            self::validMapConfiguration(['time_ranges' => [['startTime' => 'closed']]]),
            ['time_ranges' => []],
            ['Carte « my_car », time_ranges[0].days : Choisissez au moins un jour pour cette règle. La règle est ignorée.'],
        ];

        yield 'a rule that is not an object is dropped' => [
            self::validMapConfiguration(['time_ranges' => ['always']]),
            ['time_ranges' => []],
            ['Carte « my_car », time_ranges[0] : la règle horaire doit être un objet JSON. La règle est ignorée.'],
        ];

        yield 'an unknown key of a rule is reported and the rule is kept' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'start_time' => '08:00', 'startTime' => '09:00', 'endTime' => '17:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => '09:00', 'endTime' => '17:00']]],
            ['Carte « my_car », time_ranges[0] : la clé « start_time » est inconnue et sera ignorée.'],
        ];

        yield 'an absent bound is the default one, without a warning' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '09:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => '09:00', 'endTime' => '23:59']]],
            [],
        ];

        yield 'the end time of a keyword rule is ignored' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => 'open', 'endTime' => '18:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => 'open']]],
            ['Carte « my_car », time_ranges[0].endTime : la clé « endTime » est ignorée pour une règle « open ».'],
        ];

        yield 'a bound that is not a string drops the rule' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => 8]]]),
            ['time_ranges' => []],
            ["Carte « my_car », time_ranges[0].startTime : l'heure doit être une chaîne de caractères au format HH:MM. La règle est ignorée."],
        ];

        yield 'time slots win over the bounds next to them' => [
            self::validMapConfiguration(['time_ranges' => [[
                'days' => ['Monday'],
                'startTime' => '00:00',
                'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00']],
            ]]]),
            ['time_ranges' => [['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00']]]]],
            ['Carte « my_car », time_ranges[0] : les clés « startTime » et « endTime » sont ignorées à côté de « timeSlots ».'],
        ];

        yield 'an invalid and an overlapping time slot are dropped' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '8:00', 'endTime' => '12:00'],
                ['startTime' => '09:00', 'endTime' => '12:00'],
                ['startTime' => '12:00', 'endTime' => '14:00'],
                ['startTime' => '15:00', 'endTime' => '16:00'],
            ]]]]),
            ['time_ranges' => [['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '09:00', 'endTime' => '12:00'],
                ['startTime' => '15:00', 'endTime' => '16:00'],
            ]]]],
            [
                "Carte « my_car », time_ranges[0].timeSlots[0] : L'heure « 8:00 » doit être au format HH:MM, de 00:00 à 23:59. Le créneau est ignoré.",
                'Carte « my_car », time_ranges[0].timeSlots[2] : Les créneaux de 09:00 à 12:00 et de 12:00 à 14:00 se chevauchent : les heures de début et de fin sont incluses dans un créneau. Le créneau est ignoré.',
            ],
        ];

        yield 'a time slot that overlaps two others is dropped with one warning naming both' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '10:00'],
                ['startTime' => '11:00', 'endTime' => '13:00'],
                ['startTime' => '09:00', 'endTime' => '12:00'],
            ]]]]),
            ['time_ranges' => [['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '10:00'],
                ['startTime' => '11:00', 'endTime' => '13:00'],
            ]]]],
            ['Carte « my_car », time_ranges[0].timeSlots[2] : Les créneaux de 08:00 à 10:00 et de 09:00 à 12:00 se chevauchent : les heures de début et de fin sont incluses dans un créneau. Les créneaux de 11:00 à 13:00 et de 09:00 à 12:00 se chevauchent : les heures de début et de fin sont incluses dans un créneau. Le créneau est ignoré.'],
        ];

        yield 'a rule without a valid time slot is dropped' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'timeSlots' => [['startTime' => 'closed', 'endTime' => '12:00']]]]]),
            ['time_ranges' => []],
            [
                "Carte « my_car », time_ranges[0].timeSlots[0] : L'heure « closed » doit être au format HH:MM, de 00:00 à 23:59. Le créneau est ignoré.",
                'Carte « my_car », time_ranges[0].timeSlots : Ajoutez au moins un créneau horaire. La règle est ignorée.',
            ],
        ];

        yield 'time slots that are not a list drop the rule' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'timeSlots' => '08:00-12:00']]]),
            ['time_ranges' => []],
            ['Carte « my_car », time_ranges[0].timeSlots : les créneaux doivent être une liste. La règle est ignorée.'],
        ];

        yield 'a legacy slot ending at 24:00 opens the minutes it always opened' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '24:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '23:59']]],
            ["Carte « my_car », time_ranges[0] : L'heure « 24:00 » doit être au format HH:MM, de 00:00 à 23:59. Le créneau appliqué est de 08:00 à 23:59 : écrivez ces heures au format HH:MM pour le garder."],
        ];

        yield 'a legacy slot written with an h opens the minutes it always opened' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18h00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:59']]],
            ["Carte « my_car », time_ranges[0] : L'heure « 18h00 » doit être au format HH:MM, de 00:00 à 23:59. Le créneau appliqué est de 08:00 à 18:59 : écrivez ces heures au format HH:MM pour le garder."],
        ];

        yield 'a legacy slot with seconds opens the minutes it always opened' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00:00', 'endTime' => '18:00:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => '08:01', 'endTime' => '18:00']]],
            [
                "Carte « my_car », time_ranges[0] : L'heure « 08:00:00 » doit être au format HH:MM, de 00:00 à 23:59. L'heure « 18:00:00 » doit être au format HH:MM, de 00:00 à 23:59. Le créneau appliqué est de 08:01 à 18:00 : écrivez ces heures au format HH:MM pour le garder.",
            ],
        ];

        yield 'a legacy overnight slot is a closed rule' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '22:00', 'endTime' => '06:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
            ['Carte « my_car », time_ranges[0] : Le créneau de 22:00 à 06:00 passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 22:00 à 23:59 et de 00:00 à 06:00. La règle est appliquée comme une règle « closed ».'],
        ];

        yield 'a slot bound without its leading zero is a closed rule, with the bound to write' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '8:00', 'endTime' => '18:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
            ["Carte « my_car », time_ranges[0] : L'heure « 8:00 » doit être au format HH:MM, de 00:00 à 23:59. La règle est appliquée comme une règle « closed ». Corrigez la règle : écrivez « 08:00 » au lieu de « 8:00 »."],
        ];

        yield 'a keyword written with a capital letter is a closed rule, with the keyword to write' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => 'Open']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
            ["Carte « my_car », time_ranges[0] : L'heure « Open » doit être au format HH:MM, de 00:00 à 23:59. La règle est appliquée comme une règle « closed ». Corrigez la règle : écrivez « open » en minuscules."],
        ];

        yield 'a legacy slot of one minute is a closed rule' => [
            self::validMapConfiguration(['time_ranges' => [['days' => ['Monday'], 'startTime' => '10:00', 'endTime' => '10:00']]]),
            ['time_ranges' => [['days' => ['Monday'], 'startTime' => 'closed']]],
            ['Carte « my_car », time_ranges[0] : Le créneau de 10:00 à 10:00 doit finir après son début. Une règle qui n\'ouvre qu\'une minute est appliquée comme une règle « closed ».'],
        ];

        yield 'an object that breaks a rule is dropped, one warning per error' => [
            self::validMapConfiguration(['objects' => [
                self::validHttpObject(['name' => 42]),
                self::validHttpObject(['name' => 'Truck', 'latitude_json_path' => '']),
                self::validHttpObject(['name' => 'Van', 'enable_sandbox' => 'yes']),
                self::validHttpObject(['name' => 'Bus']),
            ]]),
            ['objects' => [self::validHttpObject(['name' => 'Bus'])]],
            [
                "Carte « my_car », objects[0].name : Le nom de l'objet doit être une chaîne de caractères. L'objet est ignoré.",
                "Carte « my_car », objects[1].latitude_json_path : Le chemin est obligatoire pour une source HTTP. L'objet est ignoré.",
                "Carte « my_car », objects[2].enable_sandbox : le mode simulation doit valoir true ou false. L'objet est ignoré.",
            ],
        ];

        yield 'an object that is not an object is dropped' => [
            self::validMapConfiguration(['objects' => ['car']]),
            ['objects' => []],
            ["Carte « my_car », objects[0] : l'objet géolocalisé doit être un objet JSON. L'objet est ignoré."],
        ];

        yield 'a second object with the same name is dropped' => [
            self::validMapConfiguration(['objects' => [
                self::validHttpObject(['name' => 'Car']),
                self::validHttpObject(['name' => 'car', 'url' => 'https://other.example.com/api']),
            ]]),
            ['objects' => [self::validHttpObject(['name' => 'Car'])]],
            ["Carte « my_car », objects[1].name : le nom « car » est déjà utilisé par objects[0]. L'objet est ignoré."],
        ];

        yield 'the name of a dropped object stays free' => [
            self::validMapConfiguration(['objects' => [
                self::validHttpObject(['name' => 'Car', 'url' => '']),
                self::validHttpObject(['name' => 'Car']),
            ]]),
            ['objects' => [self::validHttpObject(['name' => 'Car'])]],
            ["Carte « my_car », objects[0].url : L'URL est obligatoire pour une source HTTP. L'objet est ignoré."],
        ];

        yield 'an url that is not an absolute address is kept' => [
            self::validMapConfiguration(['objects' => [self::validHttpObject(['url' => 'https://example.com/api?label=My Van'])]]),
            ['objects' => [self::validHttpObject(['url' => 'https://example.com/api?label=My Van'])]],
            ["Carte « my_car », objects[0].url : Saisissez une adresse absolue commençant par http:// ou https://. La valeur est conservée en mode json, mais l'import la refuse."],
        ];

        yield 'an object with an unknown key and an url that is not an absolute address is kept, the unknown key reported first' => [
            self::validMapConfiguration(['objects' => [
                ['name' => 'Car', 'url' => 'relative path', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lon', 'colour' => 'red'],
            ]]),
            ['objects' => [['name' => 'Car', 'url' => 'relative path', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lon']]],
            [
                "Carte « my_car », objects[0] : la clé « colour » est inconnue et sera ignorée.",
                "Carte « my_car », objects[0].url : Saisissez une adresse absolue commençant par http:// ou https://. La valeur est conservée en mode json, mais l'import la refuse.",
            ],
        ];
    }

    /**
     * @param array<string, mixed> $mapConfiguration
     * @param array<string, mixed> $expectedNormalizedValueSubset
     * @param list<string>         $expectedWarnings
     */
    #[DataProvider('tolerantMapReadingProvider')]
    public function testMapIsReadTolerantlyWithOneWarningPerDeviation(array $mapConfiguration, array $expectedNormalizedValueSubset, array $expectedWarnings): void
    {
        $readingResult = $this->validator->readMapTolerantly($mapConfiguration, 'my_car', PivotKeptValueContext::JsonModeLog);

        $this->assertSame($expectedWarnings, $readingResult->warnings);
        foreach ($expectedNormalizedValueSubset as $key => $expectedValue) {
            $this->assertArrayHasKey($key, $readingResult->normalizedValue);
            $this->assertEquals($expectedValue, $readingResult->normalizedValue[$key], sprintf('Value of "%s"', $key));
        }
    }

    public function testTimeRulesAreReadTolerantlyByRuleIndex(): void
    {
        $readingResult = $this->validator->readTimeRulesTolerantly([
            ['days' => ['Mondy'], 'startTime' => 'closed'],
            ['days' => ['Tuesday'], 'startTime' => 'open'],
        ], 'my_car');

        $this->assertSame([1 => ['days' => ['Tuesday'], 'startTime' => 'open']], $readingResult->normalizedValue);
        $this->assertCount(2, $readingResult->warnings);
        $this->assertStringStartsWith('Carte « my_car », time_ranges[0].days[0] : ', $readingResult->warnings[0]);
    }

    public function testAbsentTimeRulesAreReadWithoutWarning(): void
    {
        $readingResult = $this->validator->readTimeRulesTolerantly(null, 'my_car');

        $this->assertSame([], $readingResult->normalizedValue);
        $this->assertSame([], $readingResult->warnings);
    }

    #[DataProvider('exampleFileProvider')]
    public function testEveryMapOfAnExampleFileIsReadTolerantlyLikeTheImportWithoutWarning(string $exampleFileRelativePath): void
    {
        $exampleFileContent = file_get_contents(dirname(__DIR__, 3) . '/' . $exampleFileRelativePath);
        $this->assertIsString($exampleFileContent);
        $decodedMapConfigurations = json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);
        $normalizedMapConfigurations = $this->validator->validate($decodedMapConfigurations)->normalizedMapConfigurations;

        foreach ($decodedMapConfigurations as $mapIndex => $mapConfiguration) {
            $readingResult = $this->validator->readMapTolerantly($mapConfiguration, $mapConfiguration['mapName'], PivotKeptValueContext::JsonModeLog);

            $this->assertSame([], $readingResult->warnings, $mapConfiguration['mapName']);
            $this->assertEquals($normalizedMapConfigurations[$mapIndex], $readingResult->normalizedValue, $mapConfiguration['mapName']);
        }
    }

    private static function mapNameImportedAsServedInJsonMode(string $mapName): string
    {
        return sprintf("Le nom « %s » est importé tel que le mode json le servait, avec la même adresse publique : renommer la carte dans l'administration change cette adresse.", $mapName);
    }

    /**
     * @return iterable<string, array{mixed, list<string>, list<string>, list<string>}>
     */
    public static function tolerantFileReadingProvider(): iterable
    {
        $mapNotServed = 'La carte est ignorée : le mode json ne la sert à aucune adresse.';
        $nameCharactersMessage = 'Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ».';

        yield 'the maps json mode never serves are dropped, the kept values are imported as they are' => [
            [
                ['mapName' => 'fleet'],
                'x',
                ['mapName' => 'fleet', 'default_zoom_level' => 3],
                ['mapName' => 'Fleet'],
                ['mapName' => 'my car', 'refresh_interval' => 1500],
            ],
            ['fleet', 'my car'],
            [
                '2e carte du fichier : la carte doit être un objet JSON. ' . $mapNotServed,
                "Carte « fleet » (3e du fichier), mapName : le nom « fleet » est déjà utilisé par la 1re carte du fichier. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l'importer.",
                "Carte « Fleet » (4e du fichier), mapName : le nom « Fleet » ne diffère que par les majuscules de « fleet », le nom de la 1re carte du fichier. Le mode json sert les deux cartes, mais l'administration ne distingue pas les majuscules dans les noms : la carte est ignorée. Créez-la de nouveau dans l'administration sous un autre nom.",
                '5e carte du fichier, mapName : ' . $nameCharactersMessage . ' ' . self::mapNameImportedAsServedInJsonMode('my car'),
                "5e carte du fichier, refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms) " . PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
            ],
            [],
        ];

        yield 'a map without a string name is dropped' => [
            [['mapName' => 'kept'], ['default_zoom_level' => 3], ['mapName' => null], ['mapName' => 123], ['mapName' => '']],
            ['kept'],
            [
                '2e carte du fichier, mapName : Le nom de la carte est obligatoire. ' . $mapNotServed,
                '3e carte du fichier, mapName : Le nom de la carte est obligatoire. ' . $mapNotServed,
                '4e carte du fichier, mapName : Le nom de la carte doit être une chaîne de caractères. ' . $mapNotServed,
                '5e carte du fichier, mapName : Le nom de la carte est obligatoire. ' . $mapNotServed,
            ],
            [],
        ];

        yield 'a map whose name no address carries is dropped' => [
            [['mapName' => 'kept'], ['mapName' => 'fleet/north'], ['mapName' => '.'], ['mapName' => '..'], ['mapName' => 'admin']],
            ['kept'],
            [
                '2e carte du fichier, mapName : ' . $nameCharactersMessage . ' ' . $mapNotServed,
                '3e carte du fichier, mapName : ' . $nameCharactersMessage . ' ' . $mapNotServed,
                '4e carte du fichier, mapName : ' . $nameCharactersMessage . ' ' . $mapNotServed,
                '5e carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. ' . $mapNotServed,
            ],
            [],
        ];

        $nameOutOfTheAdministrationAddresses = "ne peut pas figurer dans les adresses de l'administration, qui lisent le texte « %2F » comme « / ». Le mode json sert la carte, mais l'administration ne pourrait pas l'ouvrir : la carte est ignorée. Renommez-la dans GEOLOC_OBJECTS pour l'importer.";
        yield 'a map whose name holds the text %2F is dropped, since the administration addresses read it as a slash' => [
            [['mapName' => 'kept'], ['mapName' => '%2F'], ['mapName' => 'north%2Fsouth'], ['mapName' => 'north%2fsouth']],
            ['kept', 'north%2fsouth'],
            [
                '2e carte du fichier, mapName : le nom « %2F » ' . $nameOutOfTheAdministrationAddresses,
                '3e carte du fichier, mapName : le nom « north%2Fsouth » ' . $nameOutOfTheAdministrationAddresses,
                '4e carte du fichier, mapName : ' . $nameCharactersMessage . ' ' . self::mapNameImportedAsServedInJsonMode('north%2fsouth'),
            ],
            [],
        ];

        yield 'a map whose name holds a plus sign is kept, since the administration addresses keep it as it is' => [
            [['mapName' => 'kept'], ['mapName' => 'north+south']],
            ['kept', 'north+south'],
            ['2e carte du fichier, mapName : ' . $nameCharactersMessage . ' ' . self::mapNameImportedAsServedInJsonMode('north+south')],
            [],
        ];

        yield 'names that differ only by the case of an accented letter are dropped like an ASCII case' => [
            [['mapName' => 'Élan'], ['mapName' => 'élan']],
            ['Élan'],
            [
                '1re carte du fichier, mapName : ' . $nameCharactersMessage . ' ' . self::mapNameImportedAsServedInJsonMode('Élan'),
                "2e carte du fichier, mapName : le nom « élan » ne diffère que par les majuscules de « Élan », le nom de la 1re carte du fichier. Le mode json sert les deux cartes, mais l'administration ne distingue pas les majuscules dans les noms : la carte est ignorée. Créez-la de nouveau dans l'administration sous un autre nom.",
            ],
            [],
        ];

        yield 'a later exact copy of a name dropped for its case is dropped as never served' => [
            [['mapName' => 'Fleet'], ['mapName' => 'fleet'], ['mapName' => 'fleet']],
            ['Fleet'],
            [
                "Carte « fleet » (2e du fichier), mapName : le nom « fleet » ne diffère que par les majuscules de « Fleet », le nom de la 1re carte du fichier. Le mode json sert les deux cartes, mais l'administration ne distingue pas les majuscules dans les noms : la carte est ignorée. Créez-la de nouveau dans l'administration sous un autre nom.",
                "Carte « fleet » (3e du fichier), mapName : le nom « fleet » est déjà utilisé par la 2e carte du fichier. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l'importer.",
            ],
            [],
        ];

        yield 'every later copy of a name is said to repeat the first map' => [
            [['mapName' => 'fleet'], ['mapName' => 'fleet'], ['mapName' => 'fleet']],
            ['fleet'],
            [
                "Carte « fleet » (2e du fichier), mapName : le nom « fleet » est déjà utilisé par la 1re carte du fichier. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l'importer.",
                "Carte « fleet » (3e du fichier), mapName : le nom « fleet » est déjà utilisé par la 1re carte du fichier. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l'importer.",
            ],
            [],
        ];

        yield 'a root object is read as the list of its values' => [
            ['north' => ['mapName' => 'north'], 'south' => ['mapName' => 'south']],
            ['north', 'south'],
            ["fichier : La racine du fichier doit être un tableau de cartes. Les valeurs de l'objet sont lues comme les cartes, comme en mode json."],
            [],
        ];

        yield 'a map whose every time rule is dropped is said to be always open' => [
            [['mapName' => 'fleet', 'time_ranges' => [['days' => ['Mondy'], 'startTime' => 'closed']]]],
            ['fleet'],
            [
                "Carte « fleet » (1re du fichier), time_ranges[0].days[0] : « Mondy » n'est pas un jour reconnu. Le jour est ignoré.",
                'Carte « fleet » (1re du fichier), time_ranges[0].days : Choisissez au moins un jour pour cette règle. La règle est ignorée.',
                "Carte « fleet » (1re du fichier), time_ranges : Aucune règle horaire n'est gardée : la carte est toujours ouverte, comme en mode json. Corrigez ses règles dans le fichier, ou ajoutez-les ensuite dans l'administration.",
            ],
            [],
        ];

        yield 'time ranges that are not a list leave the map always open' => [
            [['mapName' => 'fleet', 'time_ranges' => 'always']],
            ['fleet'],
            [
                'Carte « fleet » (1re du fichier), time_ranges : les règles horaires doivent être une liste. Les règles horaires sont ignorées.',
                "Carte « fleet » (1re du fichier), time_ranges : Aucune règle horaire n'est gardée : la carte est toujours ouverte, comme en mode json. Corrigez ses règles dans le fichier, ou ajoutez-les ensuite dans l'administration.",
            ],
            [],
        ];

        yield 'an empty list of time rules is no deviation' => [
            [['mapName' => 'fleet', 'time_ranges' => []]],
            ['fleet'],
            [],
            [],
        ];

        yield 'a file whose every map is dropped is refused, with the reason of each map' => [
            ['x', ['mapName' => 'admin']],
            [],
            [
                '1re carte du fichier : la carte doit être un objet JSON. ' . $mapNotServed,
                '2e carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. ' . $mapNotServed,
            ],
            ['fichier : Aucune carte du fichier ne peut être importée : chacune est ignorée, pour la raison donnée par son avertissement.'],
        ];

        yield 'an empty file is refused' => [[], [], [], ['fichier : Le fichier ne contient aucune carte.']];

        yield 'a root that is not an array is refused' => ['fleet', [], [], ['fichier : La racine du fichier doit être un tableau de cartes.']];
    }

    /**
     * @param list<string> $expectedMapNames
     * @param list<string> $expectedWarnings
     * @param list<string> $expectedErrors
     */
    #[DataProvider('tolerantFileReadingProvider')]
    public function testFileIsReadTolerantlyAsJsonModeServesIt(mixed $decodedMapConfigurations, array $expectedMapNames, array $expectedWarnings, array $expectedErrors): void
    {
        $result = $this->validator->readFileTolerantly($decodedMapConfigurations);

        $this->assertSame($expectedMapNames, array_column($result->normalizedMapConfigurations, 'mapName'));
        $this->assertSame($expectedWarnings, $result->warnings);
        $this->assertSame($expectedErrors, $result->errors);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, mixed, string}>
     */
    public static function keptValueProvider(): iterable
    {
        yield 'a refresh interval that is not a whole number of seconds' => [
            ['refresh_interval' => 1500],
            'refresh_interval',
            1500,
            "Carte « my_car » (1re du fichier), refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms) " . PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
        ];

        yield 'a last known position age that is not a whole number of minutes' => [
            ['last_known_position_max_age' => 90],
            'last_known_position_max_age',
            90,
            "Carte « my_car » (1re du fichier), last_known_position_max_age : La durée d'affichage de la dernière position connue doit être un nombre entier de minutes. (valeur lue : 90 s) " . PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
        ];

        yield 'an url that is not an absolute address' => [
            ['objects' => [self::validHttpObject(['url' => '/api/position'])]],
            'objects',
            [self::validHttpObject(['url' => '/api/position'])],
            'Carte « my_car » (1re du fichier), objects[0].url : Saisissez une adresse absolue commençant par http:// ou https://. ' . PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
        ];

        yield 'a name with a space' => [
            ['mapName' => 'my car'],
            'mapName',
            'my car',
            '1re carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». ' . self::mapNameImportedAsServedInJsonMode('my car'),
        ];

        yield 'a blank name' => [
            ['mapName' => ' '],
            'mapName',
            ' ',
            '1re carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». ' . self::mapNameImportedAsServedInJsonMode(' '),
        ];

        yield 'a reserved name in another case' => [
            ['mapName' => 'Admin'],
            'mapName',
            'Admin',
            '1re carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. ' . self::mapNameImportedAsServedInJsonMode('Admin'),
        ];

        yield 'a reserved name starting with an underscore' => [
            ['mapName' => '_x'],
            'mapName',
            '_x',
            '1re carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. ' . self::mapNameImportedAsServedInJsonMode('_x'),
        ];

        $tooLongMapName = str_repeat('a', 256);
        yield 'a name longer than 255 characters' => [
            ['mapName' => $tooLongMapName],
            'mapName',
            $tooLongMapName,
            '1re carte du fichier, mapName : Le nom ne peut pas dépasser 255 caractères. ' . self::mapNameImportedAsServedInJsonMode($tooLongMapName),
        ];
    }

    /**
     * @param array<string, mixed> $overriddenKeys
     */
    #[DataProvider('keptValueProvider')]
    public function testValueJsonModeKeepsIsImportedAsItIsWithItsCorrection(array $overriddenKeys, string $keptKey, mixed $expectedKeptValue, string $expectedWarning): void
    {
        $result = $this->validator->readFileTolerantly([self::validMapConfiguration($overriddenKeys)]);

        $this->assertSame([], $result->errors);
        $this->assertSame([$expectedWarning], $result->warnings);
        $this->assertCount(1, $result->normalizedMapConfigurations);
        $this->assertSame($expectedKeptValue, $result->normalizedMapConfigurations[0][$keptKey]);
    }

    public function testNonFiniteQueryParameterDropsTheObjectWithoutAnException(): void
    {
        $decodedMapConfigurations = json_decode(
            '[{"mapName": "fleet", "objects": [{"name": "Car", "url": "https://example.com/api", "latitude_json_path": "lat", "longitude_json_path": "lng", "query_params": {"radius": 1e999}}, {"name": "Van", "url": "https://example.com/api", "latitude_json_path": "lat", "longitude_json_path": "lng"}]}]',
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $result = $this->validator->readFileTolerantly($decodedMapConfigurations);

        $this->assertSame([], $result->errors);
        $this->assertSame(['Van'], array_column($result->normalizedMapConfigurations[0]['objects'], 'name'));
        $this->assertSame(
            ["Carte « fleet » (1re du fichier), objects[0].query_params.radius : la valeur contient un nombre trop grand pour être enregistré. L'objet est ignoré."],
            $result->warnings,
        );
    }

    #[DataProvider('exampleFileProvider')]
    public function testExampleFileIsReadTolerantlyLikeTheImportWithoutWarning(string $exampleFileRelativePath): void
    {
        $exampleFileContent = file_get_contents(dirname(__DIR__, 3) . '/' . $exampleFileRelativePath);
        $this->assertIsString($exampleFileContent);
        $decodedMapConfigurations = json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);

        $result = $this->validator->readFileTolerantly($decodedMapConfigurations);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertEquals($this->validator->validate($decodedMapConfigurations)->normalizedMapConfigurations, $result->normalizedMapConfigurations);
    }

    public function testEveryKeptMapIsTheMapJsonModeReadsWithItsTimeRulesReindexed(): void
    {
        $decodedMapConfigurations = [
            self::validMapConfiguration([
                'mapName' => 'fleet',
                'refresh_interval' => 1500,
                'last_known_position_max_age' => 90,
                'time_ranges' => [
                    ['days' => ['Mondy'], 'startTime' => 'closed'],
                    ['days' => ['Tuesday'], 'startTime' => '08:00', 'endTime' => '24:00'],
                    ['days' => ['Wednesday'], 'startTime' => 'Open'],
                    ['days' => ['Thursday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '11:00', 'endTime' => '14:00']]],
                ],
                'objects' => [self::validHttpObject(['url' => '/api']), self::validHttpObject(['name' => 'Van', 'enable_sandbox' => 'yes'])],
            ]),
            self::validMapConfiguration(['mapName' => 'my car', 'default_zoom_level' => 'twelve', 'custom_message' => 42, 'time_ranges' => 'always']),
            self::validMapConfiguration(['mapName' => 'Admin', 'time_ranges' => [['startTime' => 'closed'], ['days' => ['Friday'], 'startTime' => '22:00', 'endTime' => '06:00']]]),
        ];

        $result = $this->validator->readFileTolerantly($decodedMapConfigurations);

        $this->assertSame([], $result->errors);
        $this->assertCount(3, $result->normalizedMapConfigurations);
        foreach ($decodedMapConfigurations as $mapIndex => $mapConfiguration) {
            $expectedMapConfiguration = $this->validator->readMapTolerantly($mapConfiguration, $mapConfiguration['mapName'], PivotKeptValueContext::JsonModeLog)->normalizedValue;
            $expectedMapConfiguration['time_ranges'] = array_values($expectedMapConfiguration['time_ranges']);

            $this->assertSame($expectedMapConfiguration, $result->normalizedMapConfigurations[$mapIndex], $mapConfiguration['mapName']);
        }
    }

    public function testJsonModeReadingKeepsItsOwnMessageForAKeptValue(): void
    {
        $readingResult = $this->validator->readMapTolerantly(self::validMapConfiguration(['refresh_interval' => 1500]), 'my_car', PivotKeptValueContext::JsonModeLog);

        $this->assertStringEndsWith(PivotMessages::VALUE_KEPT_IN_JSON_MODE_MESSAGE, $readingResult->warnings[0]);
    }
}
