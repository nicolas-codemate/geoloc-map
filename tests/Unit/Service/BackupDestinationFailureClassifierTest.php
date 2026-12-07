<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\BackupDestinationFailure;
use App\Exception\BackupDestinationCheckFailedException;
use App\Service\BackupDestinationFailureClassifier;
use AsyncAws\Core\AwsError\AwsError;
use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\S3\Exception\NoSuchBucketException;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToWriteFile;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use phpseclib3\Exception\NoKeyLoadedException;
use phpseclib3\Exception\UnableToConnectException;
use RuntimeException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;
use TypeError;

class BackupDestinationFailureClassifierTest extends TestCase
{
    private const string SECRET_IN_MESSAGE = 'Secret-In-Message-7c1e';
    private const string SECRET_IN_URL = 'X-Amz-Credential=AKIASECRETINURL';

    /**
     * @return iterable<string, array{Throwable, BackupDestinationFailure}>
     */
    public static function exceptionProvider(): iterable
    {
        yield 'SFTP host unreachable' => [
            UnableToConnectToSftpHost::atHostname('sftp.example.test', new UnableToConnectException('Cannot connect')),
            BackupDestinationFailure::Unreachable,
        ];
        yield 'SFTP host unreachable while listing' => [
            UnableToListContents::atLocation('', false, UnableToConnectToSftpHost::atHostname('sftp.example.test', new UnableToConnectException('Cannot connect'))),
            BackupDestinationFailure::Unreachable,
        ];
        yield 'SFTP host unreachable while writing' => [
            UnableToWriteFile::atLocation('20261207-101500-000000-manual.json.enc', 'cannot connect', UnableToConnectToSftpHost::atHostname('sftp.example.test')),
            BackupDestinationFailure::Unreachable,
        ];
        yield 'S3 endpoint unreachable while listing' => [
            UnableToListContents::atLocation('', false, UnableToListContents::atLocation('', false, new NetworkException('Could not contact remote server.', 0, new TimeoutException('Idle timeout reached')))),
            BackupDestinationFailure::Unreachable,
        ];
        yield 'S3 endpoint unreachable while deleting' => [
            UnableToDeleteFile::atLocation('20261207-101500-000000-manual.json.enc', 'network', new NetworkException('Could not contact remote server.')),
            BackupDestinationFailure::Unreachable,
        ];
        yield 'SFTP password refused' => [
            UnableToAuthenticate::withPassword('SSH_MSG_USERAUTH_FAILURE'),
            BackupDestinationFailure::AuthenticationRefused,
        ];
        yield 'SFTP private key refused while writing' => [
            UnableToWriteFile::atLocation('20261207-101500-000000-manual.json.enc', 'refused', UnableToAuthenticate::withPrivateKey()),
            BackupDestinationFailure::AuthenticationRefused,
        ];
        yield 'private key file unreadable' => [
            new UnableToLoadPrivateKey(),
            BackupDestinationFailure::PrivateKeyUnreadable,
        ];
        yield 'private key not loaded while listing' => [
            UnableToListContents::atLocation('', false, new UnableToLoadPrivateKey(null, new NoKeyLoadedException('Unable to read key'))),
            BackupDestinationFailure::PrivateKeyUnreadable,
        ];
        yield 'host fingerprint mismatch while checking the root' => [
            UnableToCheckDirectoryExistence::forLocation('', UnableToEstablishAuthenticityOfHost::becauseTheAuthenticityCantBeEstablished('sftp.example.test')),
            BackupDestinationFailure::HostFingerprintMismatch,
        ];
        yield 'S3 bucket not found while listing' => [
            UnableToListContents::atLocation('', false, UnableToListContents::atLocation('', false, self::createAwsClientException('NoSuchBucket', 404))),
            BackupDestinationFailure::BucketNotFound,
        ];
        yield 'S3 bucket not found as its own exception class' => [
            new NoSuchBucketException(self::createMockResponse(404), new AwsError('NoSuchBucket', self::SECRET_IN_MESSAGE, 'Sender', null)),
            BackupDestinationFailure::BucketNotFound,
        ];
        yield 'S3 access key unknown' => [
            UnableToWriteFile::atLocation('20261207-101500-000000-manual.json.enc', 'refused', self::createAwsClientException('InvalidAccessKeyId', 403)),
            BackupDestinationFailure::AuthenticationRefused,
        ];
        yield 'S3 secret wrong' => [
            self::createAwsClientException('SignatureDoesNotMatch', 403),
            BackupDestinationFailure::AuthenticationRefused,
        ];
        yield 'S3 write refused by the bucket policy' => [
            UnableToWriteFile::atLocation('20261207-101500-000000-manual.json.enc', 'refused', self::createAwsClientException('AccessDenied', 403)),
            BackupDestinationFailure::PermissionDenied,
        ];
        yield 'SFTP write refused (put returned false)' => [
            UnableToWriteFile::atLocation('20261207-101500-000000-manual.json.enc', 'not able to write the file'),
            BackupDestinationFailure::PermissionDenied,
        ];
        yield 'delete refused without a cause' => [
            UnableToDeleteFile::atLocation('20261207-101500-000000-manual.json.enc'),
            BackupDestinationFailure::PermissionDenied,
        ];
        yield 'directory creation refused without a cause' => [
            UnableToCreateDirectory::atLocation('backups'),
            BackupDestinationFailure::PermissionDenied,
        ];
        yield 'configured SFTP directory missing' => [
            BackupDestinationCheckFailedException::rootDirectoryNotFound(),
            BackupDestinationFailure::DirectoryNotFound,
        ];
        yield 'operations not confirmed by the listing' => [
            BackupDestinationCheckFailedException::operationsNotConfirmedByListing(),
            BackupDestinationFailure::PermissionDenied,
        ];
        yield 'write failing for an unknown cause' => [
            UnableToWriteFile::atLocation('20261207-101500-000000-manual.json.enc', 'broken', new RuntimeException('broken')),
            BackupDestinationFailure::Unexpected,
        ];
        yield 'write failing with an unknown AWS error code' => [
            UnableToWriteFile::atLocation('20261207-101500-000000-manual.json.enc', 'slow down', self::createAwsClientException('SlowDown', 429)),
            BackupDestinationFailure::Unexpected,
        ];
        yield 'listing failing for an unknown cause' => [
            UnableToListContents::atLocation('', false, new RuntimeException('broken')),
            BackupDestinationFailure::Unexpected,
        ];
        yield 'plain runtime exception' => [
            new RuntimeException('broken'),
            BackupDestinationFailure::Unexpected,
        ];
        yield 'type error' => [
            new TypeError('broken'),
            BackupDestinationFailure::Unexpected,
        ];
    }

    #[DataProvider('exceptionProvider')]
    public function testClassifiesTheExceptionChain(Throwable $throwable, BackupDestinationFailure $expectedFailure): void
    {
        $classifier = new BackupDestinationFailureClassifier();

        $this->assertSame($expectedFailure, $classifier->classify($throwable));
    }

    public function testDescribesTheClassChainForTheLog(): void
    {
        $throwable = UnableToListContents::atLocation(
            '',
            false,
            UnableToConnectToSftpHost::atHostname('sftp.example.test', new UnableToConnectException('Cannot connect')),
        );

        $description = (new BackupDestinationFailureClassifier())->describeForLog($throwable);

        $this->assertSame(
            'League\Flysystem\UnableToListContents < League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost < phpseclib3\Exception\UnableToConnectException',
            $description,
        );
    }

    public function testAddsTheAwsErrorCodeToTheLogDescription(): void
    {
        $throwable = UnableToWriteFile::atLocation(
            '20261207-101500-000000-manual.json.enc',
            'refused',
            self::createAwsClientException('AccessDenied', 403),
        );

        $description = (new BackupDestinationFailureClassifier())->describeForLog($throwable);

        $this->assertSame(
            'League\Flysystem\UnableToWriteFile < AsyncAws\Core\Exception\Http\ClientException; aws code AccessDenied',
            $description,
        );
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function exceptionWithoutExpectedFailureProvider(): iterable
    {
        foreach (self::exceptionProvider() as $caseName => [$throwable]) {
            yield $caseName => [$throwable];
        }
    }

    #[DataProvider('exceptionWithoutExpectedFailureProvider')]
    public function testLogDescriptionNeverContainsAMessage(Throwable $throwable): void
    {
        $throwableWithSecretMessage = new LogicException(self::SECRET_IN_MESSAGE . ' ' . self::SECRET_IN_URL, 0, $throwable);

        $description = (new BackupDestinationFailureClassifier())->describeForLog($throwableWithSecretMessage);

        $this->assertStringNotContainsString(self::SECRET_IN_MESSAGE, $description);
        $this->assertStringNotContainsString(self::SECRET_IN_URL, $description);
        $this->assertStringNotContainsString('sftp.example.test', $description);
        $this->assertStringNotContainsString('20261207-101500-000000-manual.json.enc', $description);
        $this->assertStringNotContainsString('broken', $description);
    }

    private static function createAwsClientException(string $awsErrorCode, int $httpStatusCode): ClientException
    {
        return new ClientException(
            self::createMockResponse($httpStatusCode),
            new AwsError($awsErrorCode, self::SECRET_IN_MESSAGE, 'Sender', null),
        );
    }

    private static function createMockResponse(int $httpStatusCode): ResponseInterface
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => $httpStatusCode]));

        $response = $httpClient->request('PUT', 'https://geoloc-backups.s3.eu-west-3.amazonaws.com/backup.json.enc?' . self::SECRET_IN_URL);

        // Reading the status keeps the mock response from throwing when it is destroyed.
        $response->getStatusCode();

        return $response;
    }
}
