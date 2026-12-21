<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\DocumentationSection;
use App\Exception\InvalidEncryptionKeyException;
use App\Service\GeolocEncryptionKeyChecker;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class GeolocEncryptionKeyCheckerTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string VALID_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string MALFORMED_KEY = 'EIrQWNt_V4gzuzXBE2Z-GddNCD9oxmiuOwl1fyMpbA';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testValidKeyFileWithOneLineBreakPassesBothChecks(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::VALID_KEY . "\n");
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        $geolocEncryptionKeyChecker->assertIsAbsentOrValid();
        $geolocEncryptionKeyChecker->assertKeyIsValid();

        $this->addToAssertionCount(2);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedKeyFileContentsProvider(): iterable
    {
        yield '42 characters decoding to 31 bytes' => [self::MALFORMED_KEY];
        yield 'two line breaks' => [self::VALID_KEY . "\n\n"];
        yield 'Windows line break' => [self::VALID_KEY . "\r\n"];
        yield 'surrounded by spaces' => [' ' . self::VALID_KEY . ' '];
    }

    #[DataProvider('malformedKeyFileContentsProvider')]
    public function testMalformedKeyFileIsRefusedByBothChecksWithItsPathButNotItsContents(string $malformedKeyFileContents): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $keyFilePath = $this->writeEncryptionKeyFile($malformedKeyFileContents);
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        foreach ([$geolocEncryptionKeyChecker->assertIsAbsentOrValid(...), $geolocEncryptionKeyChecker->assertKeyIsValid(...)] as $keyCheck) {
            $exceptionMessage = $this->catchInvalidEncryptionKeyMessage($keyCheck);

            $this->assertStringContainsString(sprintf('The key file "%s" does not hold a valid key:', $keyFilePath), $exceptionMessage);
            $this->assertStringContainsString(DocumentationSection::EncryptionKey->pointer(), $exceptionMessage);
            $this->assertStringNotContainsString(trim($malformedKeyFileContents), $exceptionMessage);
        }
    }

    public function testEmptyKeyFileIsRefusedAsMalformed(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $keyFilePath = $this->writeEncryptionKeyFile('');
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        $exceptionMessage = $this->catchInvalidEncryptionKeyMessage($geolocEncryptionKeyChecker->assertIsAbsentOrValid(...));

        $this->assertStringContainsString(sprintf('The key file "%s" does not hold a valid key:', $keyFilePath), $exceptionMessage);
    }

    public function testKeyFileThatCannotBeReadIsRefusedByBothChecks(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        mkdir($this->getEncryptionKeyFilePath());
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        foreach ([$geolocEncryptionKeyChecker->assertIsAbsentOrValid(...), $geolocEncryptionKeyChecker->assertKeyIsValid(...)] as $keyCheck) {
            $this->assertStringContainsString(
                sprintf('The key file "%s" cannot be read:', $this->getEncryptionKeyFilePath()),
                $this->catchInvalidEncryptionKeyMessage($keyCheck),
            );
        }
    }

    public function testMalformedVariableIsRefusedEvenWithAValidKeyFile(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceEncryptionKeyEnvironmentValue(self::MALFORMED_KEY);
        $this->writeEncryptionKeyFile(self::VALID_KEY);
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        $exceptionMessage = $this->catchInvalidEncryptionKeyMessage($geolocEncryptionKeyChecker->assertIsAbsentOrValid(...));

        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY is not a valid key:', $exceptionMessage);
        $this->assertStringNotContainsString(self::MALFORMED_KEY, $exceptionMessage);
    }

    public function testDatabaseModeWithoutKeyPassesTheStartCheckAndFailsTheKeyCheckNamingTheVariableAndTheFile(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        $geolocEncryptionKeyChecker->assertIsAbsentOrValid();
        $exceptionMessage = $this->catchInvalidEncryptionKeyMessage($geolocEncryptionKeyChecker->assertKeyIsValid(...));

        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY is empty.', $exceptionMessage);
        $this->assertStringContainsString(sprintf('The key file "%s" does not exist either.', $this->getEncryptionKeyFilePath()), $exceptionMessage);
    }

    public function testJsonModeWithoutKeyFailsTheKeyCheckNamingTheVariableOnly(): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::VALID_KEY);
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        $exceptionMessage = $this->catchInvalidEncryptionKeyMessage($geolocEncryptionKeyChecker->assertKeyIsValid(...));

        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY is empty.', $exceptionMessage);
        $this->assertStringNotContainsString('key file', $exceptionMessage);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validKeyFileContentsProvider(): iterable
    {
        yield 'without line break' => [self::VALID_KEY];
        yield 'with one line break' => [self::VALID_KEY . "\n"];
    }

    #[DataProvider('validKeyFileContentsProvider')]
    public function testValidKeyFileIsAUsableKey(string $validKeyFileContents): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile($validKeyFileContents);

        $this->assertTrue($this->bootGeolocEncryptionKeyChecker()->hasUsableKey());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableKeyFileContentsProvider(): iterable
    {
        yield '42 characters decoding to 31 bytes' => [self::MALFORMED_KEY];
        yield 'two line breaks' => [self::VALID_KEY . "\n\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('unusableKeyFileContentsProvider')]
    public function testMalformedKeyFileIsNoUsableKey(string $malformedKeyFileContents): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile($malformedKeyFileContents);

        $this->assertFalse($this->bootGeolocEncryptionKeyChecker()->hasUsableKey());
    }

    public function testUnreadableKeyFileIsNoUsableKey(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        mkdir($this->getEncryptionKeyFilePath());

        $this->assertFalse($this->bootGeolocEncryptionKeyChecker()->hasUsableKey());
    }

    public function testMissingKeyFileIsNoUsableKey(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();

        $this->assertFalse($this->bootGeolocEncryptionKeyChecker()->hasUsableKey());
    }

    public function testKeyFileWrittenAfterAFirstCallIsFoundByTheSameKernel(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();
        $this->assertFalse($geolocEncryptionKeyChecker->hasUsableKey());

        $this->writeEncryptionKeyFile(self::VALID_KEY);

        $this->assertTrue($geolocEncryptionKeyChecker->hasUsableKey());
    }

    public function testUsableKeyCheckNeverOpensTheBase(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::VALID_KEY);
        file_put_contents($dataDirectory . '/geoloc-map.sqlite', str_repeat('not a SQLite base ', 300));

        $this->assertTrue($this->bootGeolocEncryptionKeyChecker()->hasUsableKey());
    }

    public function testGivenKeyIsCheckedWithTheRulesOfTheKeyFile(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $geolocEncryptionKeyChecker = $this->bootGeolocEncryptionKeyChecker();

        $this->assertSame(32, strlen((string) $geolocEncryptionKeyChecker->decodeGivenKey(self::VALID_KEY)));
        foreach ([self::MALFORMED_KEY, self::VALID_KEY . "\n", ' ' . self::VALID_KEY, ''] as $malformedKey) {
            $this->assertNull($geolocEncryptionKeyChecker->decodeGivenKey($malformedKey));
        }
    }

    private function bootGeolocEncryptionKeyChecker(): GeolocEncryptionKeyChecker
    {
        self::bootKernel();
        $geolocEncryptionKeyChecker = static::getContainer()->get(GeolocEncryptionKeyChecker::class);
        $this->assertInstanceOf(GeolocEncryptionKeyChecker::class, $geolocEncryptionKeyChecker);

        return $geolocEncryptionKeyChecker;
    }

    /**
     * @param callable(): void $keyCheck
     */
    private function catchInvalidEncryptionKeyMessage(callable $keyCheck): string
    {
        try {
            $keyCheck();
        } catch (InvalidEncryptionKeyException $invalidEncryptionKeyException) {
            return $invalidEncryptionKeyException->getMessage();
        }

        $this->fail('The key check passed.');
    }
}
