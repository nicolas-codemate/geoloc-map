<?php

declare(strict_types=1);

namespace App\Tests\Integration\BackupDestination;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestination;
use App\Model\SftpConnectionSettings;
use App\Security\ThrowableLogDescriber;
use App\Service\BackupDestinationFailureClassifier;
use App\Tests\Support\RealBackupDestinationTrait;
use League\Flysystem\Filesystem;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('backup-destinations')]
class SftpAdapterTest extends TestCase
{
    use RealBackupDestinationTrait;

    private const string CLIENT_KEY_WITH_PASSPHRASE_FILE_NAME = 'client_key_with_passphrase';
    private const string CLIENT_KEY_PASSPHRASE = 'geoloc-map-test-passphrase';
    private const string WRONG_PASSWORD = 'wrong-password-6d1c0e';

    // A well-formed SHA256 fingerprint of no real key: 32 zero bytes.
    private const string WRONG_HOST_FINGERPRINT = 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private BackupDestination $passwordDestination;

    private BackupDestination $privateKeyDestination;

    private BackupDestinationFailureClassifier $classifier;

    protected function setUp(): void
    {
        $this->passwordDestination = $this->resolveRealDestination($this->readRealDestinationDsnOrSkip(self::SFTP_PASSWORD_DSN_VARIABLE));
        $this->privateKeyDestination = $this->resolveRealDestination($this->readRealDestinationDsnOrSkip(self::SFTP_PRIVATE_KEY_DSN_VARIABLE));
        $this->classifier = new BackupDestinationFailureClassifier();
    }

    public function testWritesListsAndDeletesWithAPasswordAndTheRightHostFingerprint(): void
    {
        $this->assertNotNull($this->getSftpConnectionSettings($this->passwordDestination)->hostFingerprint);

        $this->assertWritesListsAndDeletes($this->createRealFilesystem($this->passwordDestination));
    }

    public function testWritesListsAndDeletesWithAPrivateKey(): void
    {
        $this->assertWritesListsAndDeletes($this->createRealFilesystem($this->privateKeyDestination));
    }

    public function testWritesListsAndDeletesWithAPrivateKeyProtectedByAPassphrase(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->privateKeyDestination, [
            'privateKeyPath' => $this->locateClientKeyWithPassphrase(),
            'privateKeyPassphrase' => self::CLIENT_KEY_PASSPHRASE,
        ]);

        $this->assertWritesListsAndDeletes($this->createRealFilesystem($destination));
    }

    public function testTheConfiguredRootExists(): void
    {
        $this->assertTrue($this->createRealFilesystem($this->passwordDestination)->directoryExists(''));
    }

    public function testAMissingRootIsReportedAsNotExisting(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->passwordDestination, [
            'rootPath' => '/missing-directory-' . bin2hex(random_bytes(4)),
        ]);

        $this->assertFalse($this->createRealFilesystem($destination)->directoryExists(''));
    }

    public function testARefusedDeleteRaisesNothingAndTheFileStaysListed(): void
    {
        $filesystem = $this->createRealFilesystem($this->createReadOnlyDirectoryDestination());

        $filesystem->delete(self::SFTP_UNDELETABLE_FILE_NAME);

        $this->assertArrayHasKey(self::SFTP_UNDELETABLE_FILE_NAME, $this->listFileSizesByPath($filesystem));
    }

    public function testARefusedWriteIsClassifiedAsPermissionDenied(): void
    {
        $filesystem = $this->createRealFilesystem($this->createReadOnlyDirectoryDestination());
        $testFileName = $this->generateUniqueTestFileName();

        $failure = $this->catchFailureOf(static fn () => $filesystem->write($testFileName, 'refused contents'));

        $this->assertInstanceOf(UnableToWriteFile::class, $failure);
        $this->assertSame(BackupDestinationFailure::PermissionDenied, $this->classifier->classify($failure));
    }

    public function testAWrongPasswordIsClassifiedAsAuthenticationRefused(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->passwordDestination, ['password' => self::WRONG_PASSWORD]);
        $filesystem = $this->createRealFilesystem($destination);

        $failure = $this->catchFailureOf(fn () => $this->listFileSizesByPath($filesystem));

        $this->assertSame(BackupDestinationFailure::AuthenticationRefused, $this->classifier->classify($failure));
        $this->assertStringNotContainsString(self::WRONG_PASSWORD, ThrowableLogDescriber::describe($failure));
    }

    public function testAWrongHostFingerprintIsClassifiedAsHostFingerprintMismatch(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->passwordDestination, ['hostFingerprint' => self::WRONG_HOST_FINGERPRINT]);
        $filesystem = $this->createRealFilesystem($destination);

        $failure = $this->catchFailureOf(static fn () => $filesystem->directoryExists(''));

        $this->assertSame(BackupDestinationFailure::HostFingerprintMismatch, $this->classifier->classify($failure));
    }

    public function testAMissingPrivateKeyFileIsClassifiedAsPrivateKeyUnreadable(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->privateKeyDestination, [
            'privateKeyPath' => dirname($this->locateClientKeyWithPassphrase()) . '/missing_client_key',
        ]);

        $failure = $this->catchFailureOf(fn () => $this->createRealFilesystem($destination)->directoryExists(''));

        $this->assertSame(BackupDestinationFailure::PrivateKeyUnreadable, $this->classifier->classify($failure));
    }

    public function testAWrongPassphraseIsClassifiedAsPrivateKeyUnreadable(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->privateKeyDestination, [
            'privateKeyPath' => $this->locateClientKeyWithPassphrase(),
            'privateKeyPassphrase' => 'wrong-passphrase',
        ]);

        $failure = $this->catchFailureOf(fn () => $this->createRealFilesystem($destination)->directoryExists(''));

        $this->assertSame(BackupDestinationFailure::PrivateKeyUnreadable, $this->classifier->classify($failure));
    }

    public function testAnUnreachableHostIsClassifiedAsUnreachableBeforeTheLongestOperationEnds(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->passwordDestination, ['host' => self::UNREACHABLE_HOST, 'port' => 22]);
        $filesystem = $this->createRealFilesystem($destination);
        $startedAt = hrtime(true);

        $failure = $this->catchFailureOf(static fn () => $filesystem->write('unreachable.txt', 'never sent'));

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1e9;
        $this->assertSame(BackupDestinationFailure::Unreachable, $this->classifier->classify($failure));
        $this->assertLessThan(8, $elapsedSeconds);
    }

    private function assertWritesListsAndDeletes(Filesystem $filesystem): void
    {
        $testFileName = $this->generateUniqueTestFileName();
        $testFileContents = random_bytes(1500);

        $filesystem->write($testFileName, $testFileContents);
        $fileSizesAfterWrite = $this->listFileSizesByPath($filesystem);
        $filesystem->delete($testFileName);
        $fileSizesAfterDelete = $this->listFileSizesByPath($filesystem);

        $this->assertSame(strlen($testFileContents), $fileSizesAfterWrite[$testFileName] ?? null);
        $this->assertArrayNotHasKey($testFileName, $fileSizesAfterDelete);
    }

    private function createReadOnlyDirectoryDestination(): BackupDestination
    {
        return $this->replaceSftpConnectionSettings($this->passwordDestination, ['rootPath' => self::SFTP_READ_ONLY_DIRECTORY]);
    }

    private function locateClientKeyWithPassphrase(): string
    {
        $clientKeyPath = $this->getSftpConnectionSettings($this->privateKeyDestination)->privateKeyPath;
        $this->assertNotNull($clientKeyPath);

        return dirname($clientKeyPath) . '/' . self::CLIENT_KEY_WITH_PASSPHRASE_FILE_NAME;
    }

    private function getSftpConnectionSettings(BackupDestination $destination): SftpConnectionSettings
    {
        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(SftpConnectionSettings::class, $connectionSettings);

        return $connectionSettings;
    }
}
