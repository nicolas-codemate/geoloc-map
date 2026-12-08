<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\ContentEncrypter;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Service\PendingConfigurationImportStore;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;

class PendingConfigurationImportStoreTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_MARKER = 'secret-pending-import-marker-4c7d2b';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private string $dataDirectory;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-07 09:00:00');
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testSavedContentsAreReadBack(): void
    {
        $fileContents = $this->buildFileContentsWithSecret();

        $pendingImportId = $this->createStore()->save($fileContents);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $pendingImportId);
        $this->assertSame($fileContents, $this->createStore()->read($pendingImportId));
    }

    public function testPendingImportIsEncryptedAndReadableByItsOwnerOnly(): void
    {
        $pendingImportId = $this->createStore()->save($this->buildFileContentsWithSecret());

        $pendingImportFilePath = $this->pendingImportFilePath($pendingImportId);
        $encryptedContents = file_get_contents($pendingImportFilePath);
        $this->assertIsString($encryptedContents);
        // assertStringNotContainsString() would print the whole binary file on failure.
        $this->assertSame(0, substr_count($encryptedContents, self::SECRET_MARKER), 'The secret is readable in the pending import file.');
        $this->assertSame(0o600, fileperms($pendingImportFilePath) & 0o777);
        $this->assertSame(0o700, fileperms($this->dataDirectory . '/pending-imports') & 0o777);
    }

    #[DataProvider('unknownPendingImportIdProvider')]
    public function testUnknownOrMalformedIdReadsNothing(string $pendingImportId): void
    {
        $this->createStore()->save($this->buildFileContentsWithSecret());

        $this->assertNull($this->createStore()->read($pendingImportId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownPendingImportIdProvider(): iterable
    {
        yield 'unknown id' => ['0123456789abcdef0123456789abcdef'];
        yield 'parent directory' => ['../x'];
        yield 'empty' => [''];
        yield 'upper case' => ['0123456789ABCDEF0123456789ABCDEF'];
        yield 'trailing new line' => ["0123456789abcdef0123456789abcdef\n"];
    }

    public function testMalformedIdDeletesNothingOutsideThePendingImports(): void
    {
        $fileOutsidePendingImports = $this->dataDirectory . '/x.json.enc';
        file_put_contents($fileOutsidePendingImports, 'kept');
        $this->createStore()->save($this->buildFileContentsWithSecret());

        $this->createStore()->delete('../x');

        $this->assertFileExists($fileOutsidePendingImports);
    }

    public function testDeletedPendingImportIsGone(): void
    {
        $pendingImportId = $this->createStore()->save($this->buildFileContentsWithSecret());

        $this->createStore()->delete($pendingImportId);

        $this->assertFileDoesNotExist($this->pendingImportFilePath($pendingImportId));
        $this->assertNull($this->createStore()->read($pendingImportId));
    }

    public function testExpiredPendingImportIsDeletedByTheNextSave(): void
    {
        $expiredPendingImportId = $this->createStore()->save($this->buildFileContentsWithSecret());
        $recentPendingImportId = $this->createStore()->save($this->buildFileContentsWithSecret());
        $this->ageFile($this->pendingImportFilePath($expiredPendingImportId), PendingConfigurationImportStore::MAXIMUM_AGE_IN_SECONDS + 1);
        $this->ageFile($this->pendingImportFilePath($recentPendingImportId), PendingConfigurationImportStore::MAXIMUM_AGE_IN_SECONDS - 60);

        $this->createStore()->save($this->buildFileContentsWithSecret());

        $this->assertFileDoesNotExist($this->pendingImportFilePath($expiredPendingImportId));
        $this->assertFileExists($this->pendingImportFilePath($recentPendingImportId));
    }

    public function testExpiredPendingImportIsNotReadAndIsDeleted(): void
    {
        $pendingImportId = $this->createStore()->save($this->buildFileContentsWithSecret());
        $this->ageFile($this->pendingImportFilePath($pendingImportId), PendingConfigurationImportStore::MAXIMUM_AGE_IN_SECONDS + 1);

        $this->assertNull($this->createStore()->read($pendingImportId));
        $this->assertFileDoesNotExist($this->pendingImportFilePath($pendingImportId));
    }

    public function testBackupEnvelopeIsNotReadAsAPendingImport(): void
    {
        $pendingImportId = $this->createStore()->save('placeholder');

        $fileEncrypter = static::getContainer()->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        file_put_contents($this->pendingImportFilePath($pendingImportId), $fileEncrypter->encryptContents($this->buildFileContentsWithSecret()));

        $this->assertNull($this->createStore()->read($pendingImportId));
    }

    public function testAlteredPendingImportIsNotRead(): void
    {
        $pendingImportId = $this->createStore()->save($this->buildFileContentsWithSecret());
        $pendingImportFilePath = $this->pendingImportFilePath($pendingImportId);
        $encryptedContents = file_get_contents($pendingImportFilePath);
        $this->assertIsString($encryptedContents);

        $encryptedContents[-1] = chr(ord($encryptedContents[-1]) ^ 0x01);
        file_put_contents($pendingImportFilePath, $encryptedContents);

        $this->assertNull($this->createStore()->read($pendingImportId));
    }

    public function testPendingImportEncryptedWithAnotherKeyIsNotRead(): void
    {
        $pendingImportId = $this->createStore()->save($this->buildFileContentsWithSecret());

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        $this->assertNull($this->createStore()->read($pendingImportId));
    }

    /**
     * The store has no consumer yet, so the container removes it: build it from its dependencies.
     */
    private function createStore(): PendingConfigurationImportStore
    {
        $container = static::getContainer();
        $envelopeEncrypter = $container->get(EnvelopeEncrypterInterface::class);
        $this->assertInstanceOf(EnvelopeEncrypterInterface::class, $envelopeEncrypter);
        $envelopeDecrypter = $container->get(EnvelopeDecrypterInterface::class);
        $this->assertInstanceOf(EnvelopeDecrypterInterface::class, $envelopeDecrypter);
        $geolocDataDirectory = $container->get(GeolocDataDirectory::class);
        $this->assertInstanceOf(GeolocDataDirectory::class, $geolocDataDirectory);

        return new PendingConfigurationImportStore(
            new ContentEncrypter($envelopeEncrypter, $envelopeDecrypter),
            new Filesystem(),
            new OwnerOnlyFileWriter(new Filesystem()),
            $this->clock,
            static fn(): GeolocDataDirectory => $geolocDataDirectory,
        );
    }

    private function buildFileContentsWithSecret(): string
    {
        return json_encode(
            [['mapName' => 'delivery_van', 'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_MARKER]]]]],
            JSON_THROW_ON_ERROR,
        );
    }

    private function pendingImportFilePath(string $pendingImportId): string
    {
        return $this->dataDirectory . '/pending-imports/' . $pendingImportId . '.json.enc';
    }

    private function ageFile(string $filePath, int $ageInSeconds): void
    {
        touch($filePath, $this->clock->now()->getTimestamp() - $ageInSeconds);
    }
}
