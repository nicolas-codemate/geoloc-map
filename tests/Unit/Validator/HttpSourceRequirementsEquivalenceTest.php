<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Enum\GeolocationSourceType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use App\Service\PivotMapConfigurationValidator;
use App\Validator\HttpSourceRequirements;
use App\Validator\UniqueGeolocatedObjectNameValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class HttpSourceRequirementsEquivalenceTest extends TestCase
{
    private const array PROPERTY_BY_PIVOT_KEY = [
        'url' => 'url',
        'latitude_json_path' => 'latitudeJsonPath',
        'longitude_json_path' => 'longitudeJsonPath',
    ];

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

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function httpSourceProvider(): iterable
    {
        $validSource = ['url' => 'https://example.com/api', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'];

        yield 'every value valid' => [$validSource];
        yield 'url missing' => [['url' => null] + $validSource];
        yield 'url empty' => [['url' => ''] + $validSource];
        yield 'url relative' => [['url' => '/position'] + $validSource];
        yield 'url with a forbidden scheme' => [['url' => 'ftp://example.com/position'] + $validSource];
        yield 'latitude path missing' => [['latitude_json_path' => null] + $validSource];
        yield 'longitude path longer than 255 characters' => [['longitude_json_path' => str_repeat('a', 256)] + $validSource];
        yield 'nothing given' => [['url' => null, 'latitude_json_path' => null, 'longitude_json_path' => null]];
    }

    /**
     * @param array<string, mixed> $httpSource
     */
    #[DataProvider('httpSourceProvider')]
    public function testFormAndImportGiveTheSameMessages(array $httpSource): void
    {
        $this->assertSame(
            $this->collectMessagesFromTheForm($httpSource),
            $this->collectMessagesFromTheImport($httpSource),
        );
    }

    public function testEveryPivotKeyOfTheRuleHasAFormProperty(): void
    {
        $this->assertSame(
            array_keys(self::PROPERTY_BY_PIVOT_KEY),
            array_keys(HttpSourceRequirements::constraintsByPivotKey()),
        );
    }

    /**
     * @param array<string, mixed> $httpSource
     *
     * @return list<string>
     */
    private function collectMessagesFromTheForm(array $httpSource): array
    {
        $geolocatedObjectSettings = new GeolocatedObjectSettings();
        $geolocatedObjectSettings->name = 'truck';
        $geolocatedObjectSettings->sourceType = GeolocationSourceType::Http;

        foreach (self::PROPERTY_BY_PIVOT_KEY as $pivotKey => $propertyName) {
            $geolocatedObjectSettings->{$propertyName} = $httpSource[$pivotKey];
        }

        $messages = [];
        foreach ($this->validator->validate($geolocatedObjectSettings) as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }

    /**
     * @param array<string, mixed> $httpSource
     *
     * @return list<string>
     */
    private function collectMessagesFromTheImport(array $httpSource): array
    {
        $pivotValidator = new PivotMapConfigurationValidator($this->validator);
        $mapConfiguration = [
            'mapName' => 'my_car',
            'objects' => [['name' => 'truck', ...array_filter($httpSource, static fn (mixed $value): bool => null !== $value)]],
        ];

        $messages = [];
        foreach ($pivotValidator->validate([$mapConfiguration])->errors as $error) {
            $messages[] = preg_replace('/^cartes\[0\]\.objects\[0\]\.[a-z_]+ : /', '', $error) ?? $error;
        }

        return $messages;
    }
}
