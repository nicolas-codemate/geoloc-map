<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationType;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTestResult;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationTester;
use App\Service\ConfiguredBackupDestinations;
use App\Service\ConfigurationBackupStore;
use App\Service\ContentEncrypter;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupEmailSenderBuilder;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\ProgrammableMailerTransport;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use LogicException;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Address;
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

    private ProgrammableMailerTransport $mailerTransport;

    private BackupDestinationTester $tester;

    protected function setUp(): void
    {
        $this->adapterFactory = new InMemoryBackupDestinationFilesystemAdapterFactory();
        $this->logger = new BufferingLogger();
        $this->mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $unusedConfigurationBackupStore = new ConfigurationBackupStore(
            new FileEncrypter(new ContentEncrypter($this->createStub(EnvelopeEncrypterInterface::class), $this->createStub(EnvelopeDecrypterInterface::class)), new Filesystem()),
            new Filesystem(),
            new OwnerOnlyFileWriter(new Filesystem()),
            new MockClock(),
            static fn (): GeolocDataDirectory => throw new LogicException('A test e-mail never reads the data directory.'),
        );
        $this->tester = new BackupDestinationTester(
            $this->adapterFactory,
            new BackupDestinationFailureClassifier(),
            BackupEmailSenderBuilder::build($unusedConfigurationBackupStore, new MockClock(), $this->mailerTransport),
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

        $destination = $this->resolveDestination($destinationDsn);

        $result = $this->tester->test($destination);

        $this->assertEquals(BackupDestinationTestResult::succeeded($destination->type), $result);
        $this->assertTrue($result->isSuccessful());
        $this->assertSame('La destination répond : un fichier témoin a été écrit, listé puis supprimé.', $result->describeInFrench());
        $this->assertCount(1, $writtenPaths);
        $this->assertMatchesRegularExpression(self::PROBE_FILE_NAME_PATTERN, $writtenPaths[0]);
        $this->assertSame([], $this->adapterFactory->listStoredFileNames($describedDestination));
        $this->assertSame([sprintf('Backup destination "%s" test: success', $describedDestination)], $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testAnEmailDestinationReceivesATestEmailWithoutAttachment(): void
    {
        $result = $this->tester->test($this->resolveEmailDestination());

        $this->assertEquals(BackupDestinationTestResult::succeeded(BackupDestinationType::Email), $result);
        $this->assertSame('L\'e-mail de test a été accepté par le serveur d\'envoi : vérifiez qu\'il est arrivé chez chaque destinataire, indésirables compris.', $result->describeInFrench());
        $sentEmails = $this->mailerTransport->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertSame([], $sentEmails[0]->getAttachments());
        $this->assertSame([], $this->adapterFactory->listStoredFileNames(self::SFTP_DESTINATION));
        $this->assertSame(['Backup destination "email://ops@example.com" test: success'], $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testAnEmailDestinationReceivesOneTestEmailPerRecipient(): void
    {
        $result = $this->tester->test($this->resolveEmailDestination('ops@example.com, tech@example.com'));

        $this->assertTrue($result->isSuccessful());
        $sentEmails = $this->mailerTransport->listSentEmails();
        $this->assertCount(2, $sentEmails);
        $this->assertSame(['ops@example.com'], array_map(static fn (Address $address): string => $address->getAddress(), $sentEmails[0]->getTo()));
        $this->assertSame(['tech@example.com'], array_map(static fn (Address $address): string => $address->getAddress(), $sentEmails[1]->getTo()));
    }

    public function testARecipientTheServerRefusesIsNamedAndTheOtherRecipientsAreStillTested(): void
    {
        $this->mailerTransport->refuseRecipient('a-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550" for smtp.secret-host.example', 550));

        $result = $this->tester->test($this->resolveEmailDestination('a-typo@example.org, ops@example.com'));

        $this->assertFalse($result->isSuccessful());
        $this->assertSame(BackupDestinationFailure::RecipientRejected, $result->failure);
        $this->assertSame(['a-typo@example.org'], $result->refusedRecipientAddresses);
        $this->assertSame(
            'Destinataire refusé par le serveur d\'envoi : a-typo@example.org. ' . BackupDestinationFailure::RecipientRejected->describeInFrench(),
            $result->describeInFrench(),
        );
        $sentEmails = $this->mailerTransport->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertSame('ops@example.com', $sentEmails[0]->getTo()[0]->getAddress());
        $logMessages = $this->cleanLogMessages(LogLevel::INFO);
        $this->assertSame(
            [
                'Backup destination "email://a-typo@example.org,ops@example.com" test: recipient "a-typo@example.org" refused: recipient_rejected (Symfony\Component\Mailer\Exception\UnexpectedResponseException; smtp code 550)',
                'Backup destination "email://a-typo@example.org,ops@example.com" test: 1 recipients refused',
            ],
            $logMessages,
        );
        $this->assertStringNotContainsString('secret-host', implode($logMessages));
    }

    public function testSeveralRefusedRecipientsAreAllNamed(): void
    {
        $refusal = new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550);
        $this->mailerTransport->refuseRecipient('a-typo@example.org', $refusal);
        $this->mailerTransport->refuseRecipient('b-typo@example.org', $refusal);

        $result = $this->tester->test($this->resolveEmailDestination('a-typo@example.org, b-typo@example.org'));

        $this->assertSame(['a-typo@example.org', 'b-typo@example.org'], $result->refusedRecipientAddresses);
        $this->assertStringStartsWith('Destinataires refusés par le serveur d\'envoi : a-typo@example.org, b-typo@example.org. ', $result->describeInFrench());
    }

    public function testASenderRefusedByTheServerNamesNoRecipientAndStopsTheTestAtTheFirstRecipient(): void
    {
        $this->mailerTransport->failSendsWith(new UnexpectedResponseException('Expected response code "250" but got code "553", with message "553 5.7.1 Sender address rejected".', 553));

        $result = $this->tester->test($this->resolveEmailDestination('ops@example.com, tech@example.com'));

        $this->assertSame(BackupDestinationFailure::MailRejected, $result->failure);
        $this->assertSame([], $result->refusedRecipientAddresses);
        $this->assertSame(BackupDestinationFailure::MailRejected->describeInFrench(), $result->describeInFrench());
        $this->assertSame(
            ['Backup destination "email://ops@example.com,tech@example.com" test: mail_rejected (Symfony\Component\Mailer\Exception\UnexpectedResponseException; smtp code 553)'],
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testAFailureOfTheWholeDestinationStopsTheTestAtTheFirstRecipient(): void
    {
        $this->mailerTransport->failSendsWith(new TransportException('Failed to authenticate on SMTP server', 535));

        $result = $this->tester->test($this->resolveEmailDestination('ops@example.com, tech@example.com'));

        $this->assertSame(BackupDestinationFailure::MailAuthenticationRefused, $result->failure);
        $this->assertSame([], $result->refusedRecipientAddresses);
        $this->assertCount(1, $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testAnEmailDestinationTheServerRefusesGivesItsCauseWithoutTheServerAddress(): void
    {
        $this->mailerTransport->failSendsWith(new TransportException('Failed to authenticate on SMTP server at smtp.secret-host.example', 535));

        $result = $this->tester->test($this->resolveEmailDestination());

        $this->assertSame(BackupDestinationFailure::MailAuthenticationRefused, $result->failure);
        $this->assertSame(BackupDestinationFailure::MailAuthenticationRefused->describeInFrench(), $result->describeInFrench());
        $logMessages = $this->cleanLogMessages(LogLevel::INFO);
        $this->assertSame(['Backup destination "email://ops@example.com" test: mail_authentication_refused (Symfony\Component\Mailer\Exception\TransportException; smtp code 535)'], $logMessages);
        $this->assertStringNotContainsString('secret-host', implode($logMessages));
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

    private function resolveEmailDestination(string $recipients = 'ops@example.com'): BackupDestination
    {
        $emailDestination = ConfiguredBackupEmailDestinationBuilder::build($recipients, 'backup@example.org');

        return new ConfiguredBackupDestinations('', $emailDestination)->resolve()[0];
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
