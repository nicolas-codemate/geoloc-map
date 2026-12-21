<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Entity\MapDefinition;
use App\Form\Model\MapSettings;
use App\Repository\MapDefinitionRepository;
use App\Validator\CustomMessageRequirements;
use App\Validator\DefaultLatitudeRequirements;
use App\Validator\DefaultLongitudeRequirements;
use App\Validator\DefaultZoomLevelRequirements;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\MapNameRequirements;
use App\Validator\RefreshIntervalRequirements;
use App\Validator\UniqueMapNameValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class MapSettingsConstraintsTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $mapDefinitionRepositoryWithoutAnyMap = $this->createStub(MapDefinitionRepository::class);
        $mapDefinitionRepositoryWithoutAnyMap->method('existsMapNamedIgnoringCase')->willReturn(false);

        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                UniqueMapNameValidator::class => new UniqueMapNameValidator($mapDefinitionRepositoryWithoutAnyMap),
            ]))
            ->getValidator();
    }

    public function testValidSettingsHaveNoViolation(): void
    {
        $this->assertSame([], $this->collectMessagesByPath($this->createValidMapSettings()));
    }

    /**
     * @return iterable<string, array{float, string|null}>
     */
    public static function latitudeProvider(): iterable
    {
        yield 'lower bound' => [-90.0, null];
        yield 'upper bound' => [90.0, null];
        yield 'just below lower bound' => [-90.000001, 'La latitude doit être comprise entre -90 et 90.'];
        yield 'just above upper bound' => [90.000001, 'La latitude doit être comprise entre -90 et 90.'];
    }

    #[DataProvider('latitudeProvider')]
    public function testLatitudeBounds(float $latitude, ?string $expectedMessage): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->defaultLatitude = $latitude;

        $this->assertSame(self::expectedMessagesAt('defaultLatitude', $expectedMessage), $this->collectMessagesByPath($mapSettings));
    }

    /**
     * @return iterable<string, array{float, string|null}>
     */
    public static function longitudeProvider(): iterable
    {
        yield 'lower bound' => [-180.0, null];
        yield 'upper bound' => [180.0, null];
        yield 'just below lower bound' => [-180.000001, 'La longitude doit être comprise entre -180 et 180.'];
        yield 'just above upper bound' => [180.000001, 'La longitude doit être comprise entre -180 et 180.'];
    }

    #[DataProvider('longitudeProvider')]
    public function testLongitudeBounds(float $longitude, ?string $expectedMessage): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->defaultLongitude = $longitude;

        $this->assertSame(self::expectedMessagesAt('defaultLongitude', $expectedMessage), $this->collectMessagesByPath($mapSettings));
    }

    public function testMissingCoordinatesAreRefused(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->defaultLatitude = null;
        $mapSettings->defaultLongitude = null;

        $this->assertSame(
            [
                'defaultLatitude' => ['La latitude est obligatoire.'],
                'defaultLongitude' => ['La longitude est obligatoire.'],
            ],
            $this->collectMessagesByPath($mapSettings),
        );
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function zoomLevelProvider(): iterable
    {
        yield 'lower bound' => [0, null];
        yield 'upper bound' => [19, null];
        yield 'below lower bound' => [-1, 'Le niveau de zoom doit être compris entre 0 et 19.'];
        yield 'above upper bound' => [20, 'Le niveau de zoom doit être compris entre 0 et 19.'];
    }

    #[DataProvider('zoomLevelProvider')]
    public function testZoomLevelBounds(int $zoomLevel, ?string $expectedMessage): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->defaultZoomLevel = $zoomLevel;

        $this->assertSame(self::expectedMessagesAt('defaultZoomLevel', $expectedMessage), $this->collectMessagesByPath($mapSettings));
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function refreshIntervalInSecondsProvider(): iterable
    {
        $rangeMessage = "L'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes.";

        yield 'lower bound' => [1, null];
        yield 'upper bound' => [86400, null];
        yield 'below lower bound' => [0, $rangeMessage];
        yield 'negative' => [-5, $rangeMessage];
        yield 'above upper bound' => [86401, $rangeMessage];
        yield 'far above upper bound' => [PHP_INT_MAX, $rangeMessage];
        yield 'far below lower bound' => [PHP_INT_MIN, $rangeMessage];
    }

    #[DataProvider('refreshIntervalInSecondsProvider')]
    public function testRefreshIntervalBoundsInSeconds(int $refreshIntervalInSeconds, ?string $expectedMessage): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->refreshIntervalInSeconds = $refreshIntervalInSeconds;

        $this->assertSame(self::expectedMessagesAt('refreshInterval', $expectedMessage), $this->collectMessagesByPath($mapSettings));
    }

    public function testMissingRefreshIntervalIsRefused(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->refreshIntervalInSeconds = null;

        $this->assertSame(
            ['refreshInterval' => ["L'intervalle de rafraîchissement est obligatoire."]],
            $this->collectMessagesByPath($mapSettings),
        );
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function lastKnownPositionMaxAgeInMinutesProvider(): iterable
    {
        $rangeMessage = "La durée d'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes.";

        yield 'lower bound' => [0, null];
        yield 'upper bound' => [10080, null];
        yield 'below lower bound' => [-1, $rangeMessage];
        yield 'above upper bound' => [10081, $rangeMessage];
        yield 'far above upper bound, no overflow' => [PHP_INT_MAX, $rangeMessage];
        yield 'far below lower bound, no overflow' => [PHP_INT_MIN, $rangeMessage];
    }

    #[DataProvider('lastKnownPositionMaxAgeInMinutesProvider')]
    public function testLastKnownPositionMaxAgeBoundsInMinutes(int $lastKnownPositionMaxAgeInMinutes, ?string $expectedMessage): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->lastKnownPositionMaxAgeInMinutes = $lastKnownPositionMaxAgeInMinutes;

        $this->assertSame(self::expectedMessagesAt('lastKnownPositionMaxAge', $expectedMessage), $this->collectMessagesByPath($mapSettings));
    }

    public function testMissingLastKnownPositionMaxAgeIsRefused(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->lastKnownPositionMaxAgeInMinutes = null;

        $this->assertSame(
            ['lastKnownPositionMaxAge' => ["La durée d'affichage de la dernière position connue est obligatoire."]],
            $this->collectMessagesByPath($mapSettings),
        );
    }

    public function testLastKnownPositionMaxAgeIsConvertedToSeconds(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->lastKnownPositionMaxAgeInMinutes = 15;

        $this->assertSame(900, $mapSettings->getLastKnownPositionMaxAge());
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function customMessageProvider(): iterable
    {
        yield 'absent' => [null, null];
        yield 'empty' => ['', null];
        yield 'exactly 500 characters' => [str_repeat('é', 500), null];
        yield '501 characters' => [str_repeat('é', 501), 'Le message ne peut pas dépasser 500 caractères.'];
    }

    #[DataProvider('customMessageProvider')]
    public function testCustomMessageLength(?string $customMessage, ?string $expectedMessage): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->customMessage = $customMessage;

        $this->assertSame(self::expectedMessagesAt('customMessage', $expectedMessage), $this->collectMessagesByPath($mapSettings));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function mapNameProvider(): iterable
    {
        $forbiddenCharactersMessage = 'Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ».';
        $reservedMessage = 'Ce nom est réservé : choisissez-en un autre.';

        yield 'exactly 255 characters' => [str_repeat('a', 255), null];
        yield '256 characters' => [str_repeat('a', 256), 'Le nom ne peut pas dépasser 255 caractères.'];
        yield 'letters, digits, underscore and dash' => ['a-b_C9', null];
        yield 'single character' => ['a', null];
        yield 'starting with a dash' => ['-a', null];
        yield 'dot' => ['a.b', $forbiddenCharactersMessage];
        yield 'space' => ['a b', $forbiddenCharactersMessage];
        yield 'slash' => ['a/b', $forbiddenCharactersMessage];
        yield 'accented letter' => ['é', $forbiddenCharactersMessage];
        yield 'trailing newline' => ["fleet\n", $forbiddenCharactersMessage];
        yield 'empty' => ['', 'Le nom de la carte est obligatoire.'];
        yield 'absent' => [null, 'Le nom de la carte est obligatoire.'];
        yield 'admin' => ['admin', $reservedMessage];
        yield 'Admin' => ['Admin', $reservedMessage];
        yield 'ADMIN' => ['ADMIN', $reservedMessage];
        yield 'underscore prefix profiler' => ['_profiler', $reservedMessage];
        yield 'underscore alone' => ['_', $reservedMessage];
        yield 'administrator' => ['administrator', null];
        yield 'admin as a suffix' => ['my_admin', null];
        yield 'admin followed by a dash' => ['admin-2', null];
    }

    #[DataProvider('mapNameProvider')]
    public function testMapNameRules(?string $mapName, ?string $expectedMessage): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->name = $mapName;

        $this->assertSame(self::expectedMessagesAt('name', $expectedMessage), $this->collectMessagesByPath($mapSettings));
    }

    public function testRenameWithoutConfirmationIsRefused(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->originalName = 'fleet';
        $mapSettings->name = 'trucks';

        $this->assertSame(
            ['renameConfirmed' => [MapSettings::describeRenameWarning('fleet') . ' Cochez la case pour confirmer.']],
            $this->collectMessagesByPath($mapSettings),
        );
    }

    public function testRenameWithConfirmationIsAccepted(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->originalName = 'fleet';
        $mapSettings->name = 'trucks';
        $mapSettings->renameConfirmed = true;

        $this->assertSame([], $this->collectMessagesByPath($mapSettings));
    }

    public function testUnchangedNameNeedsNoConfirmation(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->originalName = 'fleet';
        $mapSettings->name = 'fleet';

        $this->assertSame([], $this->collectMessagesByPath($mapSettings));
    }

    public function testCreationNeedsNoRenameConfirmation(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->originalName = null;
        $mapSettings->name = 'brand_new';

        $this->assertSame([], $this->collectMessagesByPath($mapSettings));
    }

    public function testRefreshIntervalIsConvertedToMilliseconds(): void
    {
        $mapSettings = $this->createValidMapSettings();
        $mapSettings->refreshIntervalInSeconds = 7;

        $this->assertSame(7000, $mapSettings->getRefreshInterval());
    }

    public function testCustomMessageIsNullWhenBlankAfterTrim(): void
    {
        $mapSettings = $this->createValidMapSettings();

        $mapSettings->customMessage = "  \n\t ";
        $this->assertNull($mapSettings->getCustomMessageOrNull());

        $mapSettings->customMessage = null;
        $this->assertNull($mapSettings->getCustomMessageOrNull());

        $mapSettings->customMessage = ' Hors service ';
        $this->assertSame(' Hors service ', $mapSettings->getCustomMessageOrNull());
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function storedRefreshIntervalProvider(): iterable
    {
        yield 'whole seconds' => [5000, 5, false];
        yield '1500 ms rounded up to 2 s' => [1500, 2, true];
        yield '500 ms rounded up to 1 s' => [500, 1, true];
        yield '1001 ms rounded up to 2 s' => [1001, 2, true];
    }

    #[DataProvider('storedRefreshIntervalProvider')]
    public function testSettingsFromAStoredMapShowTheIntervalRoundedUpToWholeSeconds(
        int $storedRefreshIntervalInMilliseconds,
        int $expectedSeconds,
        bool $expectedRounded,
    ): void {
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, $storedRefreshIntervalInMilliseconds, 600, 'Hors service', new DateTimeImmutable('2026-12-06 10:00:00'));

        $mapSettings = MapSettings::fromMapDefinition($mapDefinition);

        $this->assertSame('fleet', $mapSettings->originalName);
        $this->assertSame('fleet', $mapSettings->name);
        $this->assertSame(48.8575, $mapSettings->defaultLatitude);
        $this->assertSame(2.3514, $mapSettings->defaultLongitude);
        $this->assertSame(12, $mapSettings->defaultZoomLevel);
        $this->assertSame('Hors service', $mapSettings->customMessage);
        $this->assertSame($expectedSeconds, $mapSettings->refreshIntervalInSeconds);
        $this->assertSame(10, $mapSettings->lastKnownPositionMaxAgeInMinutes);
        $this->assertSame($storedRefreshIntervalInMilliseconds, $mapSettings->storedRefreshIntervalInMilliseconds);
        $this->assertSame($expectedRounded, $mapSettings->isStoredRefreshIntervalRounded());
    }

    public function testSettingsOfANewMapHaveNoStoredRefreshInterval(): void
    {
        $this->assertFalse((new MapSettings())->isStoredRefreshIntervalRounded());
        $this->assertFalse((new MapSettings())->isStoredLastKnownPositionMaxAgeRounded());
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function storedLastKnownPositionMaxAgeProvider(): iterable
    {
        yield 'whole minutes' => [600, 10, false];
        yield 'zero' => [0, 0, false];
        yield '90 s rounded up to 2 min' => [90, 2, true];
        yield '30 s rounded up to 1 min' => [30, 1, true];
        yield '61 s rounded up to 2 min' => [61, 2, true];
    }

    #[DataProvider('storedLastKnownPositionMaxAgeProvider')]
    public function testSettingsFromAStoredMapShowTheMaxAgeRoundedUpToWholeMinutes(
        int $storedLastKnownPositionMaxAgeInSeconds,
        int $expectedMinutes,
        bool $expectedRounded,
    ): void {
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, 5000, $storedLastKnownPositionMaxAgeInSeconds, null, new DateTimeImmutable('2026-12-06 10:00:00'));

        $mapSettings = MapSettings::fromMapDefinition($mapDefinition);

        $this->assertSame($expectedMinutes, $mapSettings->lastKnownPositionMaxAgeInMinutes);
        $this->assertSame($storedLastKnownPositionMaxAgeInSeconds, $mapSettings->storedLastKnownPositionMaxAgeInSeconds);
        $this->assertSame($expectedRounded, $mapSettings->isStoredLastKnownPositionMaxAgeRounded());
    }

    /**
     * @return iterable<string, array{int|float|string|null, string|null}>
     */
    public static function pivotRefreshIntervalProvider(): iterable
    {
        $rangeMessage = "L'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes.";
        $wholeSecondsMessage = "L'intervalle de rafraîchissement doit être un nombre entier de secondes.";

        yield 'lower bound' => [1000, null];
        yield 'upper bound' => [86_400_000, null];
        yield 'below lower bound' => [999, $rangeMessage];
        yield 'above upper bound' => [86_401_000, $rangeMessage];
        yield 'not a whole number of seconds' => [1500, $wholeSecondsMessage];
        yield 'string' => ['5000', $wholeSecondsMessage];
        yield 'float' => [5000.0, $wholeSecondsMessage];
        yield 'absent' => [null, "L'intervalle de rafraîchissement est obligatoire."];
    }

    #[DataProvider('pivotRefreshIntervalProvider')]
    public function testRequirementsApplyToRawPivotValues(int|float|string|null $pivotRefreshInterval, ?string $expectedMessage): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'fleet',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => $pivotRefreshInterval,
            'last_known_position_max_age' => 600,
            'custom_message' => null,
            'objects' => [],
        ];

        $violations = $this->validator->validate($pivotMapConfiguration, $this->createPivotCollectionConstraint());

        $this->assertSame(null === $expectedMessage ? [] : [$expectedMessage], $this->extractMessages($violations));
    }

    /**
     * @return iterable<string, array{int|float|string|null, string|null}>
     */
    public static function pivotLastKnownPositionMaxAgeProvider(): iterable
    {
        $rangeMessage = "La durée d'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes.";
        $wholeMinutesMessage = "La durée d'affichage de la dernière position connue doit être un nombre entier de minutes.";

        yield 'lower bound' => [0, null];
        yield 'upper bound' => [604_800, null];
        yield 'below lower bound' => [-60, $rangeMessage];
        yield 'above upper bound' => [604_860, $rangeMessage];
        yield 'not a whole number of minutes' => [90, $wholeMinutesMessage];
        yield 'string' => ['600', $wholeMinutesMessage];
        yield 'float' => [600.0, $wholeMinutesMessage];
        yield 'absent' => [null, "La durée d'affichage de la dernière position connue est obligatoire."];
    }

    #[DataProvider('pivotLastKnownPositionMaxAgeProvider')]
    public function testLastKnownPositionMaxAgeRequirementsApplyToRawPivotValues(int|float|string|null $pivotLastKnownPositionMaxAge, ?string $expectedMessage): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'fleet',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'last_known_position_max_age' => $pivotLastKnownPositionMaxAge,
            'custom_message' => null,
            'objects' => [],
        ];

        $violations = $this->validator->validate($pivotMapConfiguration, $this->createPivotCollectionConstraint());

        $this->assertSame(null === $expectedMessage ? [] : [$expectedMessage], $this->extractMessages($violations));
    }

    public function testRequirementsRefuseEveryInvalidRawPivotField(): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'admin',
            'default_latitude' => 91,
            'default_longitude' => -181,
            'default_zoom_level' => 20,
            'refresh_interval' => 0,
            'last_known_position_max_age' => 90,
            'custom_message' => str_repeat('a', 501),
        ];

        $violations = $this->validator->validate($pivotMapConfiguration, $this->createPivotCollectionConstraint());

        $this->assertSame(
            [
                '[mapName]' => ['Ce nom est réservé : choisissez-en un autre.'],
                '[default_latitude]' => ['La latitude doit être comprise entre -90 et 90.'],
                '[default_longitude]' => ['La longitude doit être comprise entre -180 et 180.'],
                '[default_zoom_level]' => ['Le niveau de zoom doit être compris entre 0 et 19.'],
                '[refresh_interval]' => ["L'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes."],
                '[last_known_position_max_age]' => ["La durée d'affichage de la dernière position connue doit être un nombre entier de minutes."],
                '[custom_message]' => ['Le message ne peut pas dépasser 500 caractères.'],
            ],
            $this->groupMessagesByPath($violations),
        );
    }

    private function createValidMapSettings(): MapSettings
    {
        $mapSettings = new MapSettings();
        $mapSettings->name = 'fleet';
        $mapSettings->defaultLatitude = 48.8575;
        $mapSettings->defaultLongitude = 2.3514;
        $mapSettings->defaultZoomLevel = 12;
        $mapSettings->refreshIntervalInSeconds = 5;
        $mapSettings->lastKnownPositionMaxAgeInMinutes = 10;
        $mapSettings->customMessage = null;

        return $mapSettings;
    }

    private function createPivotCollectionConstraint(): Assert\Collection
    {
        return new Assert\Collection(
            fields: [
                'mapName' => new MapNameRequirements(),
                'default_latitude' => new DefaultLatitudeRequirements(),
                'default_longitude' => new DefaultLongitudeRequirements(),
                'default_zoom_level' => new DefaultZoomLevelRequirements(),
                'refresh_interval' => new RefreshIntervalRequirements(),
                'last_known_position_max_age' => new LastKnownPositionMaxAgeRequirements(),
                'custom_message' => new CustomMessageRequirements(),
            ],
            allowExtraFields: true,
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function collectMessagesByPath(MapSettings $mapSettings): array
    {
        return $this->groupMessagesByPath($this->validator->validate($mapSettings));
    }

    /**
     * @return array<string, list<string>>
     */
    private function groupMessagesByPath(iterable $violations): array
    {
        $messagesByPath = [];
        foreach ($violations as $violation) {
            $messagesByPath[$violation->getPropertyPath()][] = (string) $violation->getMessage();
        }

        return $messagesByPath;
    }

    /**
     * @return list<string>
     */
    private function extractMessages(iterable $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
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
