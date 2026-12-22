<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\FileEncrypter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ExecutionResult;

class VerifyEncryptedDataCommandTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-4f9c2b';

    private const string SECRET_BACKUP_MARKER = 'secret-backup-marker-8e3a1f';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string MALFORMED_ENCRYPTION_KEY = 'EIrQWNt_V4gzuzXBE2Z-GddNCD9oxmiuOwl1fyMpbA';

    private string $dataDirectory;

    private string $testSuiteEncryptionKey;

    protected function setUp(): void
    {
        $testSuiteEncryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'] ?? null;
        $this->assertIsString($testSuiteEncryptionKey);
        $this->testSuiteEncryptionKey = $testSuiteEncryptionKey;
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testEveryReadableValueGivesSuccessAndASummary(): void
    {
        $this->storeFleetMapsInDatabaseMode();
        $encryptedFilePath = $this->writeEncryptedFile('backup.enc');

        $executionResult = $this->runVerifyCommand([$encryptedFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString('Checked 4 stored geolocated object(s) and 1 file(s). Every value is readable.', $this->flattenDisplay($executionResult));
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testAlteredValueIsListedWithItsMapAndObject(): void
    {
        $this->storeFleetMapsInDatabaseMode();
        $this->alterStoredQueryParameters('Truck');

        $executionResult = $this->runVerifyCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertSame(
            ['Map "delivery_fleet": object "Truck" (position 1) cannot be decrypted'],
            $this->extractListedLineStarts($executionResult),
        );
        $this->assertSame('', $executionResult->getOutput());
        $this->assertStringContainsString('Checked 4 stored geolocated object(s) and 0 file(s). 1 cannot be read.', $this->flattenDisplay($executionResult));
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testBaseWrittenWithAnotherKeyListsEveryEncryptedObject(): void
    {
        $this->storeFleetMapsInDatabaseMode();

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        $executionResult = $this->runVerifyCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertSame(
            [
                'Map "delivery_fleet": object "Van" (position 0) cannot be decrypted',
                'Map "delivery_fleet": object "Truck" (position 1) cannot be decrypted',
                'Map "parked_map": object "Scooter" (position 0) cannot be decrypted',
            ],
            $this->extractListedLineStarts($executionResult),
        );
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testAlteredFileAmongTwoIsListedByItsPath(): void
    {
        $this->storeFleetMapsInDatabaseMode();
        $readableFilePath = $this->writeEncryptedFile('readable.enc');
        $alteredFilePath = $this->writeEncryptedFile('altered.enc');
        $this->flipLastByteOfFile($alteredFilePath);

        $executionResult = $this->runVerifyCommand([$readableFilePath, $alteredFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertSame(
            [sprintf('Encrypted file "%s" cannot be decrypted', $alteredFilePath)],
            $this->extractListedLineStarts($executionResult),
        );
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testAlteredValueAndAlteredFileAreBothListed(): void
    {
        $this->storeFleetMapsInDatabaseMode();
        $this->alterStoredQueryParameters('Scooter');
        $alteredFilePath = $this->writeEncryptedFile('altered.enc');
        $this->flipLastByteOfFile($alteredFilePath);

        $executionResult = $this->runVerifyCommand([$alteredFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertSame(
            [
                'Map "parked_map": object "Scooter" (position 0) cannot be decrypted',
                sprintf('Encrypted file "%s" cannot be decrypted', $alteredFilePath),
            ],
            $this->extractListedLineStarts($executionResult),
        );
        $this->assertStringContainsString('Checked 4 stored geolocated object(s) and 1 file(s). 2 cannot be read.', $this->flattenDisplay($executionResult));
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testObjectNameAndFilePathHoldingConsoleTagsAreListedAsGiven(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([
            [
                'mapName' => 'tagged_map',
                'objects' => [
                    ['name' => '<error>boom</error>', 'url' => 'https://api.example.com/boom', 'query_params' => ['api_key' => self::SECRET_API_KEY]],
                ],
            ],
        ]);
        $this->alterStoredQueryParameters('<error>boom</error>');
        mkdir($this->dataDirectory . '/<error>dir</error>', recursive: true);
        $alteredFilePath = $this->writeEncryptedFile('<error>dir</error>/f.enc');
        $this->flipLastByteOfFile($alteredFilePath);

        $executionResult = $this->runVerifyCommand([$alteredFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertSame(
            [
                'Map "tagged_map": object "<error>boom</error>" (position 0) cannot be decrypted',
                sprintf('Encrypted file "%s/<error>dir</error>/f.enc" cannot be decrypted', $this->dataDirectory),
            ],
            $this->extractListedLineStarts($executionResult),
        );
    }

    public function testMissingFileIsListed(): void
    {
        $this->storeFleetMapsInDatabaseMode();
        $missingFilePath = $this->dataDirectory . '/missing.enc';

        $executionResult = $this->runVerifyCommand([$missingFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertSame(
            [sprintf('Encrypted file "%s" cannot be read', $missingFilePath)],
            $this->extractListedLineStarts($executionResult),
        );
    }

    public function testDatabaseModeRefusesAMalformedKeyBeforeReadingTheBase(): void
    {
        $this->storeFleetMapsInDatabaseMode();

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::MALFORMED_ENCRYPTION_KEY);
        self::bootKernel();

        $executionResult = $this->runVerifyCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY is not a valid key:', $this->flattenDisplay($executionResult));
        $this->assertSame([], $this->extractListedLineStarts($executionResult));
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    /**
     * A null key means the variable is not set at all.
     *
     * @return iterable<string, array{?string}>
     */
    public static function invalidEncryptionKeyProvider(): iterable
    {
        yield 'removed' => [null];
        yield 'malformed' => [self::MALFORMED_ENCRYPTION_KEY];
    }

    #[DataProvider('invalidEncryptionKeyProvider')]
    public function testJsonModeWithoutFilesNeedsNoKeyAndNoDatabase(?string $invalidEncryptionKey): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        $this->useEncryptionKey($invalidEncryptionKey);
        self::bootKernel();

        $executionResult = $this->runVerifyCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString('json mode: no database to check.', $this->flattenDisplay($executionResult));
        $this->assertStringContainsString('Checked 0 stored geolocated object(s) and 0 file(s). Every value is readable.', $this->flattenDisplay($executionResult));
        $this->assertFileDoesNotExist($this->dataDirectory . '/geoloc-map.sqlite');
    }

    public function testJsonModeChecksTheGivenFiles(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        self::bootKernel();
        $readableFilePath = $this->writeEncryptedFile('readable.enc');
        $alteredFilePath = $this->writeEncryptedFile('altered.enc');
        $this->flipLastByteOfFile($alteredFilePath);

        $executionResult = $this->runVerifyCommand([$readableFilePath, $alteredFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertSame(
            [sprintf('Encrypted file "%s" cannot be decrypted', $alteredFilePath)],
            $this->extractListedLineStarts($executionResult),
        );
        $this->assertStringContainsString('Checked 0 stored geolocated object(s) and 2 file(s). 1 cannot be read.', $this->flattenDisplay($executionResult));
    }

    public function testJsonModeWithFilesRefusesAMissingKey(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        self::bootKernel();
        $readableFilePath = $this->writeEncryptedFile('readable.enc');

        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();

        $executionResult = $this->runVerifyCommand([$readableFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY is empty.', $this->flattenDisplay($executionResult));
    }

    public function testDatabaseModePassesWithTheKeyFileAndNeverPrintsIt(): void
    {
        $this->storeFleetMapsInDatabaseMode($this->testSuiteEncryptionKey . "\n");
        $encryptedFilePath = $this->writeEncryptedFile('backup.enc');

        $executionResult = $this->runVerifyCommand([$encryptedFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString('Checked 4 stored geolocated object(s) and 1 file(s). Every value is readable.', $this->flattenDisplay($executionResult));
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testKeyFilePathHoldingAConsoleTagIsPrintedAsItIs(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database') . '/<info>data';
        mkdir($this->dataDirectory);
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $this->dataDirectory);
        $this->removeEncryptionKeyEnvironmentValue();
        file_put_contents($this->dataDirectory . '/encryption.key', $this->testSuiteEncryptionKey);
        $this->createDatabaseSchema(self::bootKernel());
        $alteredFilePath = $this->writeEncryptedFile('altered.enc');
        $this->flipLastByteOfFile($alteredFilePath);

        $executionResult = $this->runVerifyCommand([$alteredFilePath]);

        $this->assertCommandFailed($executionResult);
        $displayWithoutSpaces = (string) preg_replace('/\s+/', '', $executionResult->getErrorOutput());
        $this->assertStringContainsString(sprintf('Checkthekeyfile"%s/encryption.key".', $this->dataDirectory), $displayWithoutSpaces);
    }

    public function testBaseWrittenWithAnotherKeyNamesTheKeyFileInUse(): void
    {
        $this->storeFleetMapsInDatabaseMode($this->testSuiteEncryptionKey);

        self::ensureKernelShutdown();
        $keyFilePath = $this->writeEncryptionKeyFile(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        $executionResult = $this->runVerifyCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            sprintf('Checked 4 stored geolocated object(s) and 0 file(s). 3 cannot be read. Check the key file "%s".', $keyFilePath),
            $this->flattenDisplay($executionResult),
        );
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testBaseWrittenWithAnotherKeyNamesTheVariableInUse(): void
    {
        $this->storeFleetMapsInDatabaseMode();

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        $executionResult = $this->runVerifyCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('3 cannot be read. Check GEOLOC_ENCRYPTION_KEY.', $this->flattenDisplay($executionResult));
    }

    public function testDatabaseModeRefusesAMalformedKeyFileWithoutPrintingIt(): void
    {
        $this->storeFleetMapsInDatabaseMode($this->testSuiteEncryptionKey);

        self::ensureKernelShutdown();
        $keyFilePath = $this->writeEncryptionKeyFile(self::MALFORMED_ENCRYPTION_KEY);
        self::bootKernel();

        $executionResult = $this->runVerifyCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(sprintf('The key file "%s" does not hold a valid key:', $keyFilePath), $this->flattenDisplay($executionResult));
        $this->assertSame([], $this->extractListedLineStarts($executionResult));
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    public function testJsonModeWithFilesNeverReadsTheKeyFile(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        self::bootKernel();
        $readableFilePath = $this->writeEncryptedFile('readable.enc');

        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile($this->testSuiteEncryptionKey);
        self::bootKernel();

        $executionResult = $this->runVerifyCommand([$readableFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY is empty.', $this->flattenDisplay($executionResult));
        $this->assertStringNotContainsString('key file', $this->flattenDisplay($executionResult));
        $this->assertDisplayHoldsNoSecretAndNoKey($executionResult);
    }

    /**
     * delivery_fleet holds Van (0), Truck (1) and Bike (2, no query parameters); parked_map holds Scooter (0).
     *
     * @param string|null $keyFileContents written to the key file, the variable then removed; null keeps the variable
     */
    private function storeFleetMapsInDatabaseMode(?string $keyFileContents = null): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');

        if (null !== $keyFileContents) {
            $this->removeEncryptionKeyEnvironmentValue();
            $this->writeEncryptionKeyFile($keyFileContents);
        }

        $this->createDatabaseSchema(self::bootKernel());

        $this->storeMapConfigurations([
            [
                'mapName' => 'delivery_fleet',
                'objects' => [
                    ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_API_KEY]],
                    ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['api_key' => self::SECRET_API_KEY]],
                    ['name' => 'Bike', 'url' => 'https://api.example.com/bike'],
                ],
            ],
            [
                'mapName' => 'parked_map',
                'objects' => [
                    ['name' => 'Scooter', 'url' => 'https://api.example.com/scooter', 'query_params' => ['api_key' => self::SECRET_API_KEY]],
                ],
            ],
        ]);
    }

    private function writeEncryptedFile(string $fileName): string
    {
        $encryptedFilePath = $this->dataDirectory . '/' . $fileName;
        $fileEncrypter = static::getContainer()->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        file_put_contents($encryptedFilePath, $fileEncrypter->encryptContents('api_key: ' . self::SECRET_BACKUP_MARKER));

        return $encryptedFilePath;
    }

    private function flipLastByteOfFile(string $filePath): void
    {
        $contents = file_get_contents($filePath);
        $this->assertIsString($contents);

        $contents[-1] = chr(ord($contents[-1]) ^ 0x01);
        file_put_contents($filePath, $contents);
    }

    private function useEncryptionKey(?string $encryptionKey): void
    {
        if (null === $encryptionKey) {
            $this->removeEncryptionKeyEnvironmentValue();

            return;
        }

        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
    }

    /**
     * @param list<string> $encryptedFilePaths
     */
    private function runVerifyCommand(array $encryptedFilePaths = []): ExecutionResult
    {
        return self::runCommand('app:encryption:verify', ['encrypted-file-paths' => $encryptedFilePaths]);
    }

    /**
     * Keeps each listed line up to "cannot be decrypted" or "cannot be read": the reason after it comes from the encryption library.
     *
     * @return list<string>
     */
    private function extractListedLineStarts(ExecutionResult $executionResult): array
    {
        preg_match_all('/^ \* (.+? cannot be (?:decrypted|read))/m', $executionResult->getErrorOutput(), $matches);

        return $matches[1];
    }

    /**
     * The blocks of the console style wrap long lines, which would split a key or a sentence.
     */
    private function flattenDisplay(ExecutionResult $executionResult): string
    {
        return (string) preg_replace('/\s+/', ' ', $executionResult->getDisplay());
    }

    private function assertDisplayHoldsNoSecretAndNoKey(ExecutionResult $executionResult): void
    {
        $displayWithoutSpaces = (string) preg_replace('/\s+/', '', $executionResult->getDisplay());

        $this->assertStringNotContainsString(self::SECRET_API_KEY, $displayWithoutSpaces);
        $this->assertStringNotContainsString(self::SECRET_BACKUP_MARKER, $displayWithoutSpaces);
        $this->assertStringNotContainsString(self::ANOTHER_VALID_ENCRYPTION_KEY, $displayWithoutSpaces);
        $this->assertStringNotContainsString(self::MALFORMED_ENCRYPTION_KEY, $displayWithoutSpaces);
        $this->assertStringNotContainsString($this->testSuiteEncryptionKey, $displayWithoutSpaces);
    }
}
