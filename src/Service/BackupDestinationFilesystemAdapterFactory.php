<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestination;
use App\Model\EmailConnectionSettings;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use AsyncAws\Core\Credentials\Credentials;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use LogicException;
use Symfony\Component\HttpClient\HttpClient;

final readonly class BackupDestinationFilesystemAdapterFactory implements BackupDestinationFilesystemAdapterFactoryInterface
{
    public const int LONGEST_OPERATION_IN_SECONDS = 8;

    private const int CONNECTION_TIMEOUT_IN_SECONDS = 5;

    public function createFilesystemAdapter(BackupDestination $backupDestination): FilesystemAdapter
    {
        $connectionSettings = $backupDestination->connectionSettings;

        return match (true) {
            $connectionSettings instanceof SftpConnectionSettings => $this->createSftpAdapter($connectionSettings),
            $connectionSettings instanceof S3ConnectionSettings => $this->createS3Adapter($connectionSettings),
            $connectionSettings instanceof EmailConnectionSettings => throw new LogicException('An e-mail destination has no filesystem.'),
        };
    }

    private function createSftpAdapter(SftpConnectionSettings $connectionSettings): SftpAdapter
    {
        $privateKeyPath = $connectionSettings->privateKeyPath;

        // The adapter would read an unreadable key file as an empty key and fail with a TypeError.
        if (null !== $privateKeyPath && !is_readable($privateKeyPath)) {
            throw new UnableToLoadPrivateKey();
        }

        $connectionProvider = new SftpConnectionProvider(
            host: $connectionSettings->host,
            username: $connectionSettings->username,
            password: $connectionSettings->password,
            privateKey: $privateKeyPath,
            passphrase: $connectionSettings->privateKeyPassphrase,
            port: $connectionSettings->port,
            timeout: self::CONNECTION_TIMEOUT_IN_SECONDS,
            // The provider retries every failure, a wrong password included: 0 means one attempt.
            maxTries: 0,
            hostFingerprint: $connectionSettings->hostFingerprint,
        );

        return new SftpAdapter($connectionProvider, $connectionSettings->rootPath);
    }

    private function createS3Adapter(S3ConnectionSettings $connectionSettings): AsyncAwsS3Adapter
    {
        $region = $connectionSettings->region;

        // An explicit endpoint keeps AWS_ENDPOINT_URL of the container from redirecting the snapshots.
        $endpoint = $connectionSettings->endpoint ?? sprintf('https://s3.%s.amazonaws.com', $region);

        $s3Client = new S3Client(
            [
                'region' => $region,
                'endpoint' => $endpoint,
                'pathStyleEndpoint' => $connectionSettings->usesPathStyleEndpoint ? 'true' : 'false',
            ],
            // Fixed credentials, unlike the default providers, which read AWS_ROLE_ARN, AWS_PROFILE or the instance metadata.
            new Credentials($connectionSettings->accessKeyId, $connectionSettings->secretAccessKey),
            // Without a client of its own, AsyncAws retries 3 times with no timeout.
            HttpClient::create([
                'timeout' => self::CONNECTION_TIMEOUT_IN_SECONDS,
                'max_duration' => self::LONGEST_OPERATION_IN_SECONDS,
            ]),
        );

        return new AsyncAwsS3Adapter(
            $s3Client,
            $connectionSettings->bucket,
            $connectionSettings->prefix,
            new BucketOwnerFullControlVisibilityConverter(),
        );
    }
}
