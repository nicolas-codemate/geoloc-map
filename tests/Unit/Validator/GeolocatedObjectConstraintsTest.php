<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Enum\GeolocationSourceType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Form\Model\QueryParameterSettings;
use App\Repository\MapDefinitionRepository;
use App\Validator\CoordinateJsonPathRequirements;
use App\Validator\GeolocatedObjectNameRequirements;
use App\Validator\GeolocatedObjectUrlRequirements;
use App\Validator\QueryParameterKeyRequirements;
use App\Validator\UniqueGeolocatedObjectNameValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class GeolocatedObjectConstraintsTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $mapDefinitionRepositoryWithoutAnyObject = $this->createStub(MapDefinitionRepository::class);
        $mapDefinitionRepositoryWithoutAnyObject->method('existsGeolocatedObjectNamedInMapIgnoringCase')->willReturn(false);

        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                UniqueGeolocatedObjectNameValidator::class => new UniqueGeolocatedObjectNameValidator($mapDefinitionRepositoryWithoutAnyObject),
            ]))
            ->getValidator();
    }

    public function testValidHttpSettingsHaveNoViolation(): void
    {
        $this->assertSame([], $this->collectMessagesByPath($this->createValidHttpSettings()));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function urlProvider(): iterable
    {
        $absoluteUrlMessage = 'Saisissez une adresse absolue commençant par http:// ou https://.';

        yield 'https with a domain' => ['https://api.example.com', null];
        yield 'http with a path and a query' => ['http://api.example.com/position?id=1', null];
        yield 'localhost with a port' => ['http://localhost:8080/x', null];
        yield 'host of a local network' => ['http://gps-box/position', null];
        yield 'relative path' => ['/position', $absoluteUrlMessage];
        yield 'relative path without slash' => ['position.json', $absoluteUrlMessage];
        yield 'protocol-relative' => ['//api.example.com/position', $absoluteUrlMessage];
        yield 'ftp' => ['ftp://api.example.com/position', $absoluteUrlMessage];
        yield 'javascript' => ['javascript:alert(1)', $absoluteUrlMessage];
        yield 'file' => ['file:///etc/passwd', $absoluteUrlMessage];
        yield 'scheme only' => ['http://', $absoluteUrlMessage];
        yield 'empty' => ['', "L'URL est obligatoire pour une source HTTP."];
        yield 'absent' => [null, "L'URL est obligatoire pour une source HTTP."];
    }

    #[DataProvider('urlProvider')]
    public function testUrlRulesOfAnHttpSource(?string $url, ?string $expectedMessage): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->url = $url;

        $this->assertSame(self::expectedMessagesAt('url', $expectedMessage), $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    public function testSimulationNeedsNeitherUrlNorPaths(): void
    {
        $geolocatedObjectSettings = new GeolocatedObjectSettings();
        $geolocatedObjectSettings->name = 'truck';
        $geolocatedObjectSettings->sourceType = GeolocationSourceType::Sandbox;

        $this->assertSame([], $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    public function testSimulationDoesNotValidateTheHiddenHttpFields(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->sourceType = GeolocationSourceType::Sandbox;
        $geolocatedObjectSettings->url = 'not a url';
        $geolocatedObjectSettings->latitudeJsonPath = str_repeat('a', 300);

        $this->assertSame([], $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    public function testHttpSourceWithoutPathsIsRefused(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->latitudeJsonPath = null;
        $geolocatedObjectSettings->longitudeJsonPath = '';

        $this->assertSame(
            [
                'latitudeJsonPath' => ['Le chemin est obligatoire pour une source HTTP.'],
                'longitudeJsonPath' => ['Le chemin est obligatoire pour une source HTTP.'],
            ],
            $this->collectMessagesByPath($geolocatedObjectSettings),
        );
    }

    public function testMissingSourceTypeIsRefused(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->sourceType = null;

        $this->assertSame(['sourceType' => ['Choisissez un type de source.']], $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function nameProvider(): iterable
    {
        yield 'exactly 255 characters' => [str_repeat('é', 255), null];
        yield '256 characters' => [str_repeat('é', 256), 'Le nom ne peut pas dépasser 255 caractères.'];
        yield 'with spaces and accents' => ['Véhicule 1', null];
        yield 'empty' => ['', "Le nom de l'objet est obligatoire."];
        yield 'absent' => [null, "Le nom de l'objet est obligatoire."];
    }

    #[DataProvider('nameProvider')]
    public function testNameRules(?string $name, ?string $expectedMessage): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->name = $name;

        $this->assertSame(self::expectedMessagesAt('name', $expectedMessage), $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    public function testPathOverTheStorageLimitIsRefused(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->latitudeJsonPath = str_repeat('a', 256);

        $this->assertSame(
            ['latitudeJsonPath' => ['Le chemin ne peut pas dépasser 255 caractères.']],
            $this->collectMessagesByPath($geolocatedObjectSettings),
        );
    }

    public function testQueryParameterWithoutKeyIsRefused(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->queryParameters = [$this->createQueryParameter(null, 'value')];

        $this->assertSame(
            ['queryParameters[0].key' => ['La clé du paramètre est obligatoire.']],
            $this->collectMessagesByPath($geolocatedObjectSettings),
        );
    }

    public function testDuplicateQueryParameterKeysAreRefusedOnTheLaterRow(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->queryParameters = [
            $this->createQueryParameter('device_id', '1'),
            $this->createQueryParameter('units', 'metric'),
            $this->createQueryParameter('device_id', '2'),
        ];

        $this->assertSame(
            ['queryParameters[2].key' => ['Deux paramètres portent la clé « device_id ».']],
            $this->collectMessagesByPath($geolocatedObjectSettings),
        );
    }

    public function testSecretRenamedToNonSecretWithoutValueIsRefused(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->storedSecretQueryParameterKeys = ['api_key'];
        $geolocatedObjectSettings->queryParameters = [$this->createQueryParameter('device_id', null, 'api_key')];

        $this->assertSame(
            ['queryParameters[0].value' => ["Saisissez à nouveau la valeur : sous une clé qui n'évoque pas un secret, elle serait affichée en clair."]],
            $this->collectMessagesByPath($geolocatedObjectSettings),
        );
    }

    public function testSecretRenamedToNonSecretWithAValueIsAccepted(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->storedSecretQueryParameterKeys = ['api_key'];
        $geolocatedObjectSettings->queryParameters = [$this->createQueryParameter('device_id', '42', 'api_key')];

        $this->assertSame([], $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    public function testSecretRenamedToAnotherSecretWithoutValueIsAccepted(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->storedSecretQueryParameterKeys = ['api_key'];
        $geolocatedObjectSettings->queryParameters = [$this->createQueryParameter('access_token', null, 'api_key')];

        $this->assertSame([], $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    public function testNonSecretWithoutValueIsAccepted(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->queryParameters = [$this->createQueryParameter('device_id', null, 'device_id')];

        $this->assertSame([], $this->collectMessagesByPath($geolocatedObjectSettings));
    }

    public function testQueryParameterKeyThatIsNotUtf8GivesOnlyTheKeyMessageEvenWhenRepeated(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->queryParameters = [
            $this->createQueryParameter("dev\xC3\x28ice", '1'),
            $this->createQueryParameter("dev\xC3\x28ice", '2'),
        ];

        $this->assertSame(
            [
                'queryParameters[0].key' => ["La clé du paramètre contient des caractères qui ne sont pas en UTF-8\u{202F}: saisissez-la de nouveau."],
                'queryParameters[1].key' => ["La clé du paramètre contient des caractères qui ne sont pas en UTF-8\u{202F}: saisissez-la de nouveau."],
            ],
            $this->collectMessagesByPath($geolocatedObjectSettings),
        );
    }

    public function testQueryParameterValueThatIsNotUtf8GivesOnlyTheValueMessage(): void
    {
        $geolocatedObjectSettings = $this->createValidHttpSettings();
        $geolocatedObjectSettings->queryParameters = [$this->createQueryParameter('device_id', "\xC3\x28")];

        $this->assertSame(
            ['queryParameters[0].value' => ["La valeur du paramètre contient des caractères qui ne sont pas en UTF-8\u{202F}: saisissez-la de nouveau."]],
            $this->collectMessagesByPath($geolocatedObjectSettings),
        );
    }

    public function testRequirementsApplyToRawPivotValues(): void
    {
        $pivotObject = [
            'name' => '',
            'url' => 'ftp://example.com',
            'latitude_json_path' => '',
            'longitude_json_path' => 12,
            'query_params_key' => '',
        ];

        $violations = $this->validator->validate($pivotObject, new Assert\Collection(
            fields: [
                'name' => new GeolocatedObjectNameRequirements(),
                'url' => new GeolocatedObjectUrlRequirements(),
                'latitude_json_path' => new CoordinateJsonPathRequirements(),
                'longitude_json_path' => new CoordinateJsonPathRequirements(),
                'query_params_key' => new QueryParameterKeyRequirements(),
            ],
        ));

        $messagesByPath = [];
        foreach ($violations as $violation) {
            $messagesByPath[$violation->getPropertyPath()][] = (string) $violation->getMessage();
        }

        $this->assertSame(
            [
                '[name]' => ["Le nom de l'objet est obligatoire."],
                '[url]' => ['Saisissez une adresse absolue commençant par http:// ou https://.'],
                '[latitude_json_path]' => ['Le chemin est obligatoire pour une source HTTP.'],
                '[longitude_json_path]' => ['Le chemin doit être une chaîne de caractères.'],
                '[query_params_key]' => ['La clé du paramètre est obligatoire.'],
            ],
            $messagesByPath,
        );
    }

    private function createValidHttpSettings(): GeolocatedObjectSettings
    {
        $geolocatedObjectSettings = new GeolocatedObjectSettings();
        $geolocatedObjectSettings->mapDefinitionId = 1;
        $geolocatedObjectSettings->name = 'My Vehicle';
        $geolocatedObjectSettings->sourceType = GeolocationSourceType::Http;
        $geolocatedObjectSettings->url = 'https://api.example.com/position';
        $geolocatedObjectSettings->latitudeJsonPath = 'data.latitude';
        $geolocatedObjectSettings->longitudeJsonPath = 'data.longitude';

        return $geolocatedObjectSettings;
    }

    private function createQueryParameter(?string $key, ?string $value, ?string $storedKey = null): QueryParameterSettings
    {
        $queryParameter = new QueryParameterSettings();
        $queryParameter->key = $key;
        $queryParameter->value = $value;
        $queryParameter->storedKey = $storedKey;

        return $queryParameter;
    }

    /**
     * @return array<string, list<string>>
     */
    private function collectMessagesByPath(GeolocatedObjectSettings $geolocatedObjectSettings): array
    {
        $messagesByPath = [];
        foreach ($this->validator->validate($geolocatedObjectSettings) as $violation) {
            $messagesByPath[$violation->getPropertyPath()][] = (string) $violation->getMessage();
        }

        return $messagesByPath;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function expectedMessagesAt(string $propertyPath, ?string $expectedMessage): array
    {
        if (null === $expectedMessage) {
            return [];
        }

        return [$propertyPath => [$expectedMessage]];
    }
}
