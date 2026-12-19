<?php

declare(strict_types=1);

namespace App\Tests\Integration\BackupDestination;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestination;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationFilesystemAdapterFactory;
use App\Service\BackupDestinationTester;
use App\Service\BackupEmailRecipientLoop;
use App\Service\ConfigurationBackupStore;
use App\Service\ContentEncrypter;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupEmailSenderBuilder;
use App\Tests\Support\RealBackupDestinationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;

#[Group('backup-destinations')]
class TesterAgainstRealServersTest extends TestCase
{
    use RealBackupDestinationTrait;

    private const string WRONG_PASSWORD = 'wrong-password-4e9a2b';

    private BufferingLogger $logger;

    private BackupDestinationTester $tester;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
        $unusedConfigurationBackupStore = new ConfigurationBackupStore(
            new FileEncrypter(new ContentEncrypter($this->createStub(EnvelopeEncrypterInterface::class), $this->createStub(EnvelopeDecrypterInterface::class)), new Filesystem()),
            new Filesystem(),
            new OwnerOnlyFileWriter(new Filesystem()),
            new MockClock(),
            static fn (): GeolocDataDirectory => throw new LogicException('A destination test never reads the data directory.'),
        );
        $this->tester = new BackupDestinationTester(
            new BackupDestinationFilesystemAdapterFactory(),
            new BackupDestinationFailureClassifier(),
            new BackupEmailRecipientLoop(new BackupDestinationFailureClassifier()),
            BackupEmailSenderBuilder::build($unusedConfigurationBackupStore, new MockClock()),
            $this->logger,
        );
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function destinationDsnVariableProvider(): iterable
    {
        yield 'sftp with a password' => [self::SFTP_PASSWORD_DSN_VARIABLE];
        yield 'sftp with a private key' => [self::SFTP_PRIVATE_KEY_DSN_VARIABLE];
        yield 's3' => [self::S3_DSN_VARIABLE];
    }

    #[DataProvider('destinationDsnVariableProvider')]
    public function testSuccessLeavesNoProbeOnTheServer(string $destinationDsnVariable): void
    {
        $destination = $this->resolveRealDestination($this->readRealDestinationDsnOrSkip($destinationDsnVariable));
        $fileNamesBeforeTest = array_keys($this->listFileSizesByPath($this->createRealFilesystem($destination)));

        $result = $this->tester->test($destination);

        $this->assertNull($result->failure);
        $this->assertSame($fileNamesBeforeTest, array_keys($this->listFileSizesByPath($this->createRealFilesystem($destination))));
    }

    public function testAnUnreachableHostIsUnreachable(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->resolveSftpPasswordDestination(), ['host' => self::UNREACHABLE_HOST, 'port' => 22]);

        $this->assertSame(BackupDestinationFailure::Unreachable, $this->tester->test($destination)->failure);
    }

    public function testAWrongPasswordIsAuthenticationRefused(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->resolveSftpPasswordDestination(), ['password' => self::WRONG_PASSWORD]);

        $this->assertSame(BackupDestinationFailure::AuthenticationRefused, $this->tester->test($destination)->failure);
        foreach ($this->logger->cleanLogs() as [, $loggedMessage]) {
            $this->assertStringNotContainsString(self::WRONG_PASSWORD, $loggedMessage);
        }
    }

    public function testAMissingDirectoryIsDirectoryNotFound(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->resolveSftpPasswordDestination(), [
            'rootPath' => '/missing-directory-' . bin2hex(random_bytes(4)),
        ]);

        $this->assertSame(BackupDestinationFailure::DirectoryNotFound, $this->tester->test($destination)->failure);
    }

    public function testAReadOnlyDirectoryIsPermissionDenied(): void
    {
        $destination = $this->replaceSftpConnectionSettings($this->resolveSftpPasswordDestination(), ['rootPath' => self::SFTP_READ_ONLY_DIRECTORY]);
        $fileNamesBeforeTest = array_keys($this->listFileSizesByPath($this->createRealFilesystem($destination)));

        $result = $this->tester->test($destination);

        $this->assertSame(BackupDestinationFailure::PermissionDenied, $result->failure);
        $this->assertSame($fileNamesBeforeTest, array_keys($this->listFileSizesByPath($this->createRealFilesystem($destination))));
    }

    private function resolveSftpPasswordDestination(): BackupDestination
    {
        return $this->resolveRealDestination($this->readRealDestinationDsnOrSkip(self::SFTP_PASSWORD_DSN_VARIABLE));
    }
}
