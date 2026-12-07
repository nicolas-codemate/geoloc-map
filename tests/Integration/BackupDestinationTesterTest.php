<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTestResult;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationTester;
use App\Service\ConfiguredBackupDestinations;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Throwable;

class BackupDestinationTesterTest extends TestCase
{
    private const string SFTP_USER_NAME = 'geoloc-tester-user';
    private const string SFTP_PASSWORD = 'Sftp-Password-Tester-2c6e';
    private const string S3_ACCESS_KEY_ID = 'AKIADESTINATIONTESTER';
    private const string S3_SECRET_ACCESS_KEY = 'S3-Secret-Tester-7f3a';

    private const string SFTP_DESTINATION_DSN = 'sftp://' . self::SFTP_USER_NAME . ':' . self::SFTP_PASSWORD . '@backup.example.com/srv/geoloc';
    private const string S3_DESTINATION_DSN = 's3://' . self::S3_ACCESS_KEY_ID . ':' . self::S3_SECRET_ACCESS_KEY . '@geoloc-backups/production?region=eu-west-3';

    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';
    private const string S3_DESTINATION = 's3://s3.eu-west-3.amazonaws.com/geoloc-backups/production';

    private const string PROBE_FILE_NAME_PATTERN = '/^\.geoloc-map-destination-test-[0-9a-f]{32}$/';

    private InMemoryBackupDestinationFilesystemAdapterFactory $adapterFactory;

    private BufferingLogger $logger;

    private BackupDestinationTester $tester;

    protected function setUp(): void
    {
        $this->adapterFactory = new InMemoryBackupDestinationFilesystemAdapterFactory();
        $this->logger = new BufferingLogger();
        $this->tester = new BackupDestinationTester(
            $this->adapterFactory,
            new BackupDestinationFailureClassifier(),
            $this->logger,
        );
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function destinationProvider(): iterable
    {
        yield 'sftp' => [self::SFTP_DESTINATION_DSN, self::SFTP_DESTINATION];
        yield 's3' => [self::S3_DESTINATION_DSN, self::S3_DESTINATION];
    }

    #[DataProvider('destinationProvider')]
    public function testSuccessWritesListsAndDeletesTheProbeAndLeavesNoFile(string $destinationDsn, string $describedDestination): void
    {
        $writtenPaths = [];
        $this->adapterFactory->runBeforeEachWrite($describedDestination, static function (string $path) use (&$writtenPaths): void {
            $writtenPaths[] = $path;
        });

        $result = $this->tester->test($this->resolveDestination($destinationDsn));

        $this->assertEquals(BackupDestinationTestResult::succeeded(), $result);
        $this->assertTrue($result->isSuccessful());
        $this->assertSame('La destination répond : un fichier témoin a été écrit, listé puis supprimé.', $result->describeInFrench());
        $this->assertCount(1, $writtenPaths);
        $this->assertMatchesRegularExpression(self::PROBE_FILE_NAME_PATTERN, $writtenPaths[0]);
        $this->assertSame([], $this->adapterFactory->listStoredFileNames($describedDestination));
        $this->assertSame([sprintf('Backup destination "%s" test: success', $describedDestination)], $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testEachTestWritesAProbeWithAnotherName(): void
    {
        $writtenPaths = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function (string $path) use (&$writtenPaths): void {
            $writtenPaths[] = $path;
        });
        $destination = $this->resolveDestination(self::SFTP_DESTINATION_DSN);

        $this->tester->test($destination);
        $this->tester->test($destination);

        $this->assertCount(2, array_unique($writtenPaths));
    }

    public function testADeleteTheServerRefusesSilentlyIsPermissionDeniedAndTheProbeStays(): void
    {
        $this->adapterFactory->refuseDeletes(self::SFTP_DESTINATION);

        $result = $this->tester->test($this->resolveDestination(self::SFTP_DESTINATION_DSN));

        $this->assertSame(BackupDestinationFailure::PermissionDenied, $result->failure);
        $this->assertFalse($result->isSuccessful());
        $storedFileNames = $this->adapterFactory->listStoredFileNames(self::SFTP_DESTINATION);
        $this->assertCount(1, $storedFileNames);
        $this->assertMatchesRegularExpression(self::PROBE_FILE_NAME_PATTERN, $storedFileNames[0]);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" test: permission_denied (App\Exception\BackupDestinationCheckFailedException)'],
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writeTheListingDoesNotConfirmProvider(): iterable
    {
        yield 'empty listing' => ['listNothing'];
        yield 'truncated write' => ['truncateWrites'];
    }

    #[DataProvider('writeTheListingDoesNotConfirmProvider')]
    public function testAWriteTheListingDoesNotConfirmIsPermissionDeniedAndTheProbeIsDeleted(string $misbehaviour): void
    {
        $this->adapterFactory->{$misbehaviour}(self::SFTP_DESTINATION);

        $result = $this->tester->test($this->resolveDestination(self::SFTP_DESTINATION_DSN));

        $this->assertSame(BackupDestinationFailure::PermissionDenied, $result->failure);
        $this->assertSame([], $this->adapterFactory->listStoredFileNames(self::SFTP_DESTINATION));
    }

    public function testAMissingSftpDirectoryIsDirectoryNotFoundAndNothingIsWritten(): void
    {
        $this->adapterFactory->removeRootDirectory(self::SFTP_DESTINATION);
        $writtenPaths = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function (string $path) use (&$writtenPaths): void {
            $writtenPaths[] = $path;
        });

        $result = $this->tester->test($this->resolveDestination(self::SFTP_DESTINATION_DSN));

        $this->assertSame(BackupDestinationFailure::DirectoryNotFound, $result->failure);
        $this->assertSame([], $writtenPaths);
    }

    public function testAnS3PrefixNeedsNoDirectory(): void
    {
        $this->adapterFactory->removeRootDirectory(self::S3_DESTINATION);

        $result = $this->tester->test($this->resolveDestination(self::S3_DESTINATION_DSN));

        $this->assertTrue($result->isSuccessful());
    }

    /**
     * @return iterable<string, array{Throwable, BackupDestinationFailure}>
     */
    public static function connectionFailureProvider(): iterable
    {
        yield 'unreachable host' => [UnableToConnectToSftpHost::atHostname('backup.example.com'), BackupDestinationFailure::Unreachable];
        yield 'wrong password' => [UnableToAuthenticate::withPassword(), BackupDestinationFailure::AuthenticationRefused];
        yield 'unreadable private key' => [new UnableToLoadPrivateKey(), BackupDestinationFailure::PrivateKeyUnreadable];
        yield 'other host key' => [UnableToEstablishAuthenticityOfHost::becauseTheAuthenticityCantBeEstablished('backup.example.com'), BackupDestinationFailure::HostFingerprintMismatch];
        yield 'unrecognised failure' => [new RuntimeException('Something else went wrong'), BackupDestinationFailure::Unexpected];
    }

    #[DataProvider('connectionFailureProvider')]
    public function testAConnectionFailureGivesItsCauseWithoutThrowing(Throwable $connectionFailure, BackupDestinationFailure $expectedFailure): void
    {
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, $connectionFailure);

        $result = $this->tester->test($this->resolveDestination(self::SFTP_DESTINATION_DSN));

        $this->assertSame($expectedFailure, $result->failure);
        $this->assertSame($expectedFailure->describeInFrench(), $result->describeInFrench());
        $this->assertSame(
            [sprintf('Backup destination "sftp://backup.example.com:22/srv/geoloc" test: %s (%s)', $expectedFailure->value, $connectionFailure::class)],
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testAWriteTheServerRefusesIsPermissionDenied(): void
    {
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function (string $path): void {
            throw UnableToWriteFile::atLocation($path);
        });

        $result = $this->tester->test($this->resolveDestination(self::SFTP_DESTINATION_DSN));

        $this->assertSame(BackupDestinationFailure::PermissionDenied, $result->failure);
        $this->assertSame([], $this->adapterFactory->listStoredFileNames(self::SFTP_DESTINATION));
    }

    public function testNoCredentialReachesALogMessageOrItsContext(): void
    {
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, new RuntimeException('Login refused for ' . self::SFTP_DESTINATION_DSN));

        $this->tester->test($this->resolveDestination(self::SFTP_DESTINATION_DSN));
        $this->tester->test($this->resolveDestination(self::S3_DESTINATION_DSN));

        $loggedEntries = $this->logger->cleanLogs();
        $this->assertCount(2, $loggedEntries);
        foreach ($loggedEntries as [, $loggedMessage, $loggedContext]) {
            $loggedText = $loggedMessage . json_encode($loggedContext, JSON_THROW_ON_ERROR);
            foreach ([self::SFTP_USER_NAME, self::SFTP_PASSWORD, self::S3_ACCESS_KEY_ID, self::S3_SECRET_ACCESS_KEY] as $credential) {
                $this->assertStringNotContainsString($credential, $loggedText);
            }
        }
    }

    private function resolveDestination(string $destinationDsn): BackupDestination
    {
        return new ConfiguredBackupDestinations($destinationDsn, ConfiguredBackupEmailDestinationBuilder::buildInactive())->resolve()[0];
    }

    /**
     * @return list<string>
     */
    private function cleanLogMessages(string $logLevel): array
    {
        $logMessages = [];
        foreach ($this->logger->cleanLogs() as [$loggedLevel, $loggedMessage]) {
            if ($loggedLevel === $logLevel) {
                $logMessages[] = $loggedMessage;
            }
        }

        return $logMessages;
    }
}
