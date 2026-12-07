<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\BackupDestinationType;
use App\Model\BackupDestination;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use App\Service\BackupDestinationFilesystemAdapterFactory;
use DateTimeImmutable;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Config;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use PHPUnit\Framework\TestCase;

class BackupDestinationFilesystemAdapterFactoryTest extends TestCase
{
    private const string ACCESS_KEY_ID = 'AKIAFACTORYTEST';
    private const array AWS_ENVIRONMENT_VARIABLES = ['AWS_ENDPOINT_URL', 'AWS_ROLE_ARN', 'AWS_PROFILE'];

    /** @var array<string, mixed> */
    private array $savedAwsEnvironmentValues = [];

    protected function setUp(): void
    {
        foreach (self::AWS_ENVIRONMENT_VARIABLES as $environmentVariableName) {
            if (array_key_exists($environmentVariableName, $_ENV)) {
                $this->savedAwsEnvironmentValues[$environmentVariableName] = $_ENV[$environmentVariableName];
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (self::AWS_ENVIRONMENT_VARIABLES as $environmentVariableName) {
            unset($_ENV[$environmentVariableName]);
        }

        foreach ($this->savedAwsEnvironmentValues as $environmentVariableName => $savedValue) {
            $_ENV[$environmentVariableName] = $savedValue;
        }
    }

    public function testCreatesAnSftpAdapterWithoutConnecting(): void
    {
        $factory = new BackupDestinationFilesystemAdapterFactory();

        $filesystemAdapter = $factory->createFilesystemAdapter($this->createSftpDestination(privateKeyPath: null));

        $this->assertInstanceOf(SftpAdapter::class, $filesystemAdapter);
    }

    public function testCreatesANewAdapterAtEachCall(): void
    {
        $factory = new BackupDestinationFilesystemAdapterFactory();
        $sftpDestination = $this->createSftpDestination(privateKeyPath: null);

        $this->assertNotSame(
            $factory->createFilesystemAdapter($sftpDestination),
            $factory->createFilesystemAdapter($sftpDestination),
        );
    }

    public function testRefusesAnUnreadablePrivateKeyFile(): void
    {
        $factory = new BackupDestinationFilesystemAdapterFactory();

        $this->expectException(UnableToLoadPrivateKey::class);

        $factory->createFilesystemAdapter($this->createSftpDestination(privateKeyPath: '/run/secrets/missing-geoloc-backup-key'));
    }

    public function testAwsS3AdapterIgnoresTheAwsEnvironmentVariables(): void
    {
        $_ENV['AWS_ENDPOINT_URL'] = 'https://other-endpoint.example.test';
        $_ENV['AWS_ROLE_ARN'] = 'arn:aws:iam::123456789012:role/other-role';
        $_ENV['AWS_PROFILE'] = 'other-profile';
        $factory = new BackupDestinationFilesystemAdapterFactory();

        $filesystemAdapter = $factory->createFilesystemAdapter($this->createS3Destination(endpoint: null, usesPathStyleEndpoint: false));

        $this->assertInstanceOf(AsyncAwsS3Adapter::class, $filesystemAdapter);
        // Signing happens locally: a role read from AWS_ROLE_ARN would call STS here.
        $signedUrl = $filesystemAdapter->temporaryUrl('snapshot.json.enc', new DateTimeImmutable('+5 minutes'), new Config());
        $this->assertStringStartsWith('https://geoloc-backups.s3.eu-west-3.amazonaws.com/geoloc/snapshot.json.enc?', $signedUrl);
        $this->assertStringContainsString('X-Amz-Credential=' . self::ACCESS_KEY_ID . '%2F', $signedUrl);
        $this->assertStringContainsString('%2Feu-west-3%2Fs3%2F', $signedUrl);
    }

    public function testS3CompatibleAdapterUsesTheConfiguredEndpointInPathStyle(): void
    {
        $factory = new BackupDestinationFilesystemAdapterFactory();

        $filesystemAdapter = $factory->createFilesystemAdapter($this->createS3Destination(endpoint: 'http://s3mock:9090', usesPathStyleEndpoint: true));

        $signedUrl = $filesystemAdapter->temporaryUrl('snapshot.json.enc', new DateTimeImmutable('+5 minutes'), new Config());
        $this->assertStringStartsWith('http://s3mock:9090/geoloc-backups/geoloc/snapshot.json.enc?', $signedUrl);
    }

    private function createSftpDestination(?string $privateKeyPath): BackupDestination
    {
        return new BackupDestination(
            position: 1,
            type: BackupDestinationType::Sftp,
            displayedHost: 'sftp.example.test:22',
            displayedPath: '/upload',
            connectionSettings: new SftpConnectionSettings(
                host: 'sftp.example.test',
                port: 22,
                username: 'tester',
                password: null === $privateKeyPath ? 'tester-password' : null,
                privateKeyPath: $privateKeyPath,
                privateKeyPassphrase: null,
                hostFingerprint: null,
                rootPath: '/upload',
            ),
        );
    }

    private function createS3Destination(?string $endpoint, bool $usesPathStyleEndpoint): BackupDestination
    {
        return new BackupDestination(
            position: 1,
            type: BackupDestinationType::S3,
            displayedHost: 's3.eu-west-3.amazonaws.com',
            displayedPath: '/geoloc-backups/geoloc',
            connectionSettings: new S3ConnectionSettings(
                bucket: 'geoloc-backups',
                prefix: 'geoloc',
                region: 'eu-west-3',
                endpoint: $endpoint,
                usesPathStyleEndpoint: $usesPathStyleEndpoint,
                accessKeyId: self::ACCESS_KEY_ID,
                secretAccessKey: 'factory-test-secret',
            ),
        );
    }
}
