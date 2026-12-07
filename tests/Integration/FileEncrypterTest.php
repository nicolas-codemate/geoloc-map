<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\UnreadableEncryptedFileException;
use App\Service\FileEncrypter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

class FileEncrypterTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_MARKER = 'secret-backup-marker-8e3a1f';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string CANNOT_BE_DECRYPTED_MESSAGE = 'cannot be decrypted: it is altered, truncated, not an encrypted file, or encrypted with another key.';

    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = $this->useTemporarySqliteDatabase('database');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testBinaryFileIsDecryptedBackToTheSameBytes(): void
    {
        $plainFilePath = $this->writeWorkingFile('plain.bin', random_bytes(100_000));

        $this->getFileEncrypter()->encryptFile($plainFilePath, $this->workingFilePath('plain.bin.enc'));
        $this->getFileEncrypter()->decryptFile($this->workingFilePath('plain.bin.enc'), $this->workingFilePath('decrypted.bin'));

        $this->assertFileEquals($plainFilePath, $this->workingFilePath('decrypted.bin'));
    }

    public function testTextFileIsStoredWithoutItsSecretAndDecryptedBack(): void
    {
        $plainFilePath = $this->writeWorkingFile('plain.txt', "map: delivery_van\napi_key: " . self::SECRET_MARKER . "\n");

        $this->getFileEncrypter()->encryptFile($plainFilePath, $this->workingFilePath('plain.txt.enc'));

        $encryptedContents = file_get_contents($this->workingFilePath('plain.txt.enc'));
        $this->assertIsString($encryptedContents);
        // assertStringNotContainsString() would print the whole binary file on failure.
        $this->assertSame(0, substr_count($encryptedContents, self::SECRET_MARKER), 'The secret is readable in the encrypted file.');

        $this->assertSame(
            file_get_contents($plainFilePath),
            $this->getFileEncrypter()->decryptFileContents($this->workingFilePath('plain.txt.enc')),
        );
    }

    /**
     * @param Closure(string): string $alterEncryptedContents
     */
    #[DataProvider('alteredEncryptedContentsProvider')]
    public function testAlteredFileIsRefusedAndNothingIsWritten(Closure $alterEncryptedContents): void
    {
        $plainFilePath = $this->writeWorkingFile('plain.txt', 'api_key: ' . self::SECRET_MARKER);
        $encryptedFilePath = $this->workingFilePath('plain.txt.enc');
        $this->getFileEncrypter()->encryptFile($plainFilePath, $encryptedFilePath);

        $encryptedContents = file_get_contents($encryptedFilePath);
        $this->assertIsString($encryptedContents);
        file_put_contents($encryptedFilePath, $alterEncryptedContents($encryptedContents));

        $this->assertDecryptionIsRefusedAndWritesNothing($encryptedFilePath);
    }

    /**
     * @return iterable<string, array{Closure(string): string}>
     */
    public static function alteredEncryptedContentsProvider(): iterable
    {
        yield 'one byte flipped in the middle' => [static function (string $encryptedContents): string {
            $middleOffset = intdiv(strlen($encryptedContents), 2);
            $encryptedContents[$middleOffset] = chr(ord($encryptedContents[$middleOffset]) ^ 0x01);

            return $encryptedContents;
        }];
        yield 'last byte flipped' => [static function (string $encryptedContents): string {
            $encryptedContents[-1] = chr(ord($encryptedContents[-1]) ^ 0x01);

            return $encryptedContents;
        }];
        yield 'truncated' => [static fn(string $encryptedContents): string => substr($encryptedContents, 0, -10)];
        yield 'one byte appended' => [static fn(string $encryptedContents): string => $encryptedContents . "\x00"];
        yield 'replaced by text' => [static fn(string $encryptedContents): string => 'not an encrypted file'];
        yield 'replaced by random bytes' => [static fn(string $encryptedContents): string => random_bytes(200)];
        yield 'emptied' => [static fn(string $encryptedContents): string => ''];
    }

    public function testFileEncryptedWithAnotherKeyIsRefused(): void
    {
        $plainFilePath = $this->writeWorkingFile('plain.txt', 'api_key: ' . self::SECRET_MARKER);
        $encryptedFilePath = $this->workingFilePath('plain.txt.enc');
        $this->getFileEncrypter()->encryptFile($plainFilePath, $encryptedFilePath);

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        $this->assertDecryptionIsRefusedAndWritesNothing($encryptedFilePath);
    }

    public function testStoredColumnValueIsRefusedAsAFile(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_van',
            'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_MARKER]]],
        ]]);
        $storedColumnValue = $this->getDatabaseConnection()->fetchOne("SELECT query_parameters FROM geolocated_object_definition WHERE name = 'Van'");
        $this->assertIsString($storedColumnValue);

        $columnValueFilePath = $this->writeWorkingFile('column-value.enc', $storedColumnValue);

        $this->assertDecryptionIsRefusedAndWritesNothing($columnValueFilePath);
    }

    public function testMissingFileIsRefusedWithItsOwnMessage(): void
    {
        $missingFilePath = $this->workingFilePath('missing.enc');

        try {
            $this->getFileEncrypter()->decryptFile($missingFilePath, $this->workingFilePath('decrypted.txt'));
            $this->fail('A missing encrypted file was accepted.');
        } catch (UnreadableEncryptedFileException $exception) {
            $this->assertSame(
                sprintf('Encrypted file "%s" cannot be read: it is missing, is a directory, or its permissions refuse reading.', $missingFilePath),
                $exception->getMessage(),
            );
        }

        $this->assertFileDoesNotExist($this->workingFilePath('decrypted.txt'));
    }

    public function testContentsAreEncryptedInMemoryWithoutTheirSecretAndDecryptedBack(): void
    {
        $plainContents = '[{"mapName":"delivery_van","query_params":{"api_key":"' . self::SECRET_MARKER . '"}}]';

        $encryptedContents = $this->getFileEncrypter()->encryptContents($plainContents);

        // assertStringNotContainsString() would print the whole binary contents on failure.
        $this->assertSame(0, substr_count($encryptedContents, self::SECRET_MARKER), 'The secret is readable in the encrypted contents.');
        $this->assertSame($plainContents, $this->getFileEncrypter()->decryptContents($encryptedContents));
    }

    public function testContentsEncryptedInMemoryAreReadAsAnEncryptedFile(): void
    {
        $plainContents = 'api_key: ' . self::SECRET_MARKER;
        $encryptedFilePath = $this->writeWorkingFile('contents.enc', $this->getFileEncrypter()->encryptContents($plainContents));

        $this->assertSame($plainContents, $this->getFileEncrypter()->decryptFileContents($encryptedFilePath));
    }

    /**
     * @param Closure(string): string $alterEncryptedContents
     */
    #[DataProvider('alteredEncryptedContentsProvider')]
    public function testAlteredContentsAreRefusedInMemory(Closure $alterEncryptedContents): void
    {
        $encryptedContents = $this->getFileEncrypter()->encryptContents('api_key: ' . self::SECRET_MARKER);

        $this->expectException(KeyManagementExceptionInterface::class);

        $this->getFileEncrypter()->decryptContents($alterEncryptedContents($encryptedContents));
    }

    public function testContentsEncryptedWithAnotherKeyAreRefusedInMemory(): void
    {
        $encryptedContents = $this->getFileEncrypter()->encryptContents('api_key: ' . self::SECRET_MARKER);

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        $this->expectException(KeyManagementExceptionInterface::class);

        $this->getFileEncrypter()->decryptContents($encryptedContents);
    }

    private function assertDecryptionIsRefusedAndWritesNothing(string $encryptedFilePath): void
    {
        $decryptedFilePath = $this->workingFilePath('decrypted.txt');

        try {
            $this->getFileEncrypter()->decryptFile($encryptedFilePath, $decryptedFilePath);
            $this->fail('An unreadable encrypted file was decrypted.');
        } catch (UnreadableEncryptedFileException $exception) {
            $this->assertSame(
                sprintf('Encrypted file "%s" %s', $encryptedFilePath, self::CANNOT_BE_DECRYPTED_MESSAGE),
                $exception->getMessage(),
            );
        }

        $this->assertFileDoesNotExist($decryptedFilePath);
    }

    private function getFileEncrypter(): FileEncrypter
    {
        $fileEncrypter = static::getContainer()->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);

        return $fileEncrypter;
    }

    private function writeWorkingFile(string $fileName, string $contents): string
    {
        $filePath = $this->workingFilePath($fileName);
        file_put_contents($filePath, $contents);

        return $filePath;
    }

    private function workingFilePath(string $fileName): string
    {
        return $this->workingDirectory . '/' . $fileName;
    }
}
