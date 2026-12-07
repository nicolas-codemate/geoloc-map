<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationType;
use App\Exception\InvalidBackupDestinationException;
use App\Model\BackupDestination;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use LogicException;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Inject it through a service closure: GEOLOC_BACKUP_DESTINATIONS is then resolved, and checked, in database mode only.
 */
final readonly class ConfiguredBackupDestinations
{
    private const int DEFAULT_SFTP_PORT = 22;

    // AsyncAws signs with this region when an S3-compatible endpoint is given without one.
    private const string DEFAULT_REGION_WITH_ENDPOINT = 'us-east-1';

    private const array ACCEPTED_ENDPOINT_SCHEMES = ['http', 'https'];

    private const string ACCEPTED_REGION_PATTERN = '/^[a-z0-9-]+$/D';

    // A host name, an IPv4 address, or an IPv6 address between brackets.
    private const string ACCEPTED_HOST_PATTERN = '/^(?:[A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\])$/D';

    public function __construct(
        #[Autowire(env: 'GEOLOC_BACKUP_DESTINATIONS')]
        #[SensitiveParameter]
        private string $configuredDestinations,
        private ConfiguredBackupEmailDestination $configuredBackupEmailDestination,
    ) {
    }

    /**
     * @return list<BackupDestination>
     *
     * @throws InvalidBackupDestinationException
     */
    public function resolve(): array
    {
        $destinationEntries = preg_split('/\s+/', $this->configuredDestinations, -1, PREG_SPLIT_NO_EMPTY);
        if (false === $destinationEntries) {
            throw new LogicException('GEOLOC_BACKUP_DESTINATIONS cannot be split into entries.');
        }

        $destinations = [];
        $positionByDescription = [];
        foreach ($destinationEntries as $entryIndex => $destinationEntry) {
            $position = $entryIndex + 1;
            $destination = $this->parseEntry($position, $destinationEntry);
            $destinationDescription = $destination->describe();

            if (array_key_exists($destinationDescription, $positionByDescription)) {
                throw InvalidBackupDestinationException::duplicateDestination($positionByDescription[$destinationDescription], $position, $destinationDescription);
            }

            $positionByDescription[$destinationDescription] = $position;
            $destinations[] = $destination;
        }

        $emailDestination = $this->configuredBackupEmailDestination->resolve(count($destinations) + 1);
        if (null !== $emailDestination) {
            $destinations[] = $emailDestination;
        }

        return $destinations;
    }

    private function parseEntry(int $position, #[SensitiveParameter] string $destinationEntry): BackupDestination
    {
        // Every entry carries credentials, so it holds one "@": a second one comes from two entries joined by a comma or a semicolon, which would be read as one URL.
        if (1 !== substr_count($destinationEntry, '@')) {
            throw InvalidBackupDestinationException::notExactlyOneAtSign($position);
        }

        $urlParts = parse_url($destinationEntry);
        if (false === $urlParts || !isset($urlParts['scheme'], $urlParts['host']) || isset($urlParts['fragment'])) {
            throw InvalidBackupDestinationException::malformed($position);
        }

        $scheme = strtolower($urlParts['scheme']);
        $parsedDestinationType = BackupDestinationType::tryFrom($scheme) ?? throw InvalidBackupDestinationException::unknownScheme($position, $scheme);
        $destinationType = match ($parsedDestinationType) {
            BackupDestinationType::Sftp, BackupDestinationType::S3 => $parsedDestinationType,
            BackupDestinationType::Email => throw InvalidBackupDestinationException::unknownScheme($position, $scheme),
        };
        if (!$this->isAcceptedHost($urlParts['host'])) {
            throw InvalidBackupDestinationException::invalidHost($position, $destinationType);
        }

        $queryParameters = $this->parseQueryParameters($position, $destinationType, $urlParts['query'] ?? '');

        return match ($destinationType) {
            BackupDestinationType::Sftp => $this->buildSftpDestination($position, $urlParts, $queryParameters),
            BackupDestinationType::S3 => $this->buildS3Destination($position, $urlParts, $queryParameters),
        };
    }

    /**
     * Values are decoded with rawurldecode(), so a "+" stays a "+" (AWS secrets often hold one).
     *
     * @return array<string, string>
     */
    private function parseQueryParameters(int $position, BackupDestinationType $destinationType, #[SensitiveParameter] string $queryString): array
    {
        $acceptedQueryKeys = $this->listAcceptedQueryKeys($destinationType);
        $queryParameters = [];

        foreach (explode('&', $queryString) as $queryPart) {
            if ('' === $queryPart) {
                continue;
            }

            if (!str_contains($queryPart, '=')) {
                throw InvalidBackupDestinationException::queryParameterWithoutValue($position);
            }

            [$encodedQueryKey, $encodedQueryValue] = explode('=', $queryPart, 2);
            $queryKey = rawurldecode($encodedQueryKey);

            if (!in_array($queryKey, $acceptedQueryKeys, true)) {
                throw InvalidBackupDestinationException::unknownQueryKey($position, $destinationType, $acceptedQueryKeys);
            }

            if (array_key_exists($queryKey, $queryParameters)) {
                throw InvalidBackupDestinationException::repeatedQueryKey($position, $queryKey);
            }

            $queryValue = rawurldecode($encodedQueryValue);
            if ('' === $queryValue) {
                throw InvalidBackupDestinationException::emptyQueryValue($position, $queryKey);
            }

            $queryParameters[$queryKey] = $queryValue;
        }

        return $queryParameters;
    }

    /**
     * @return list<string>
     */
    private function listAcceptedQueryKeys(BackupDestinationType $destinationType): array
    {
        return match ($destinationType) {
            BackupDestinationType::Sftp => ['private_key', 'passphrase', 'host_fingerprint'],
            BackupDestinationType::S3 => ['region', 'endpoint', 'path_style'],
            BackupDestinationType::Email => throw new LogicException('Refused by parseEntry().'),
        };
    }

    /**
     * @param array{host: string, port?: int, user?: string, pass?: string, path?: string} $urlParts
     * @param array<string, string> $queryParameters
     */
    private function buildSftpDestination(int $position, #[SensitiveParameter] array $urlParts, #[SensitiveParameter] array $queryParameters): BackupDestination
    {
        $username = rawurldecode($urlParts['user'] ?? '');
        if ('' === $username) {
            throw InvalidBackupDestinationException::missingPart($position, BackupDestinationType::Sftp, 'the user name');
        }

        $password = rawurldecode($urlParts['pass'] ?? '');
        $hasPassword = '' !== $password;
        $privateKeyPath = $queryParameters['private_key'] ?? null;
        $privateKeyPassphrase = $queryParameters['passphrase'] ?? null;

        if ($hasPassword && null !== $privateKeyPath) {
            throw InvalidBackupDestinationException::passwordAndPrivateKey($position);
        }

        if (!$hasPassword && null === $privateKeyPath) {
            throw InvalidBackupDestinationException::missingPart($position, BackupDestinationType::Sftp, 'the password or the private_key parameter');
        }

        if (null !== $privateKeyPassphrase && null === $privateKeyPath) {
            throw InvalidBackupDestinationException::passphraseWithoutPrivateKey($position);
        }

        if (null !== $privateKeyPath && !str_starts_with($privateKeyPath, '/')) {
            throw InvalidBackupDestinationException::relativePrivateKeyPath($position);
        }

        $encodedPath = $urlParts['path'] ?? '';
        if ('' === $encodedPath) {
            throw InvalidBackupDestinationException::missingPart($position, BackupDestinationType::Sftp, 'the path');
        }

        $rootPath = rtrim($this->decodePath($position, BackupDestinationType::Sftp, $encodedPath), '/');
        if ('' === $rootPath) {
            throw InvalidBackupDestinationException::rootPath($position);
        }

        $host = $urlParts['host'];
        $port = $urlParts['port'] ?? self::DEFAULT_SFTP_PORT;

        return new BackupDestination(
            position: $position,
            type: BackupDestinationType::Sftp,
            displayedHost: sprintf('%s:%d', $host, $port),
            displayedPath: $rootPath,
            connectionSettings: new SftpConnectionSettings(
                host: $host,
                port: $port,
                username: $username,
                password: $hasPassword ? $password : null,
                privateKeyPath: $privateKeyPath,
                privateKeyPassphrase: $privateKeyPassphrase,
                hostFingerprint: $queryParameters['host_fingerprint'] ?? null,
                rootPath: $rootPath,
            ),
        );
    }

    /**
     * @param array{host: string, port?: int, user?: string, pass?: string, path?: string} $urlParts
     * @param array<string, string> $queryParameters
     */
    private function buildS3Destination(int $position, #[SensitiveParameter] array $urlParts, array $queryParameters): BackupDestination
    {
        $accessKeyId = rawurldecode($urlParts['user'] ?? '');
        if ('' === $accessKeyId) {
            throw InvalidBackupDestinationException::missingPart($position, BackupDestinationType::S3, 'the access key id');
        }

        $secretAccessKey = rawurldecode($urlParts['pass'] ?? '');
        if ('' === $secretAccessKey) {
            throw InvalidBackupDestinationException::missingPart($position, BackupDestinationType::S3, 'the secret access key');
        }

        if (isset($urlParts['port'])) {
            throw InvalidBackupDestinationException::portOnBucket($position);
        }

        $bucket = $urlParts['host'];
        $prefix = trim($this->decodePath($position, BackupDestinationType::S3, $urlParts['path'] ?? ''), '/');

        $endpoint = $queryParameters['endpoint'] ?? null;
        $region = $queryParameters['region'] ?? null;
        if (null !== $region && 1 !== preg_match(self::ACCEPTED_REGION_PATTERN, $region)) {
            throw InvalidBackupDestinationException::invalidRegion($position);
        }

        if (null === $endpoint) {
            if (null === $region) {
                throw InvalidBackupDestinationException::missingRegion($position);
            }

            $displayedHost = sprintf('s3.%s.amazonaws.com', $region);
        } else {
            $displayedHost = $this->describeEndpointHost($position, $endpoint);
            $region ??= self::DEFAULT_REGION_WITH_ENDPOINT;
        }

        // Most S3-compatible storages (MinIO, Garage, a host name without a wildcard DNS) only answer path-style requests.
        $usesPathStyleEndpoint = $this->parsePathStyle($position, $queryParameters['path_style'] ?? null, null !== $endpoint);

        return new BackupDestination(
            position: $position,
            type: BackupDestinationType::S3,
            displayedHost: $displayedHost,
            displayedPath: '' === $prefix ? '/' . $bucket : sprintf('/%s/%s', $bucket, $prefix),
            connectionSettings: new S3ConnectionSettings(
                bucket: $bucket,
                prefix: $prefix,
                region: $region,
                endpoint: $endpoint,
                usesPathStyleEndpoint: $usesPathStyleEndpoint,
                accessKeyId: $accessKeyId,
                secretAccessKey: $secretAccessKey,
            ),
        );
    }

    private function describeEndpointHost(int $position, string $endpoint): string
    {
        $endpointParts = parse_url($endpoint);
        if (false === $endpointParts || !isset($endpointParts['scheme'], $endpointParts['host'])) {
            throw InvalidBackupDestinationException::invalidEndpoint($position);
        }

        $hasAcceptedScheme = in_array(strtolower($endpointParts['scheme']), self::ACCEPTED_ENDPOINT_SCHEMES, true);
        $holdsCredentials = isset($endpointParts['user']) || isset($endpointParts['pass']);
        if (!$hasAcceptedScheme || $holdsCredentials || !$this->isAcceptedHost($endpointParts['host'])) {
            throw InvalidBackupDestinationException::invalidEndpoint($position);
        }

        if (!isset($endpointParts['port'])) {
            return $endpointParts['host'];
        }

        return sprintf('%s:%d', $endpointParts['host'], $endpointParts['port']);
    }

    private function isAcceptedHost(string $host): bool
    {
        return 1 === preg_match(self::ACCEPTED_HOST_PATTERN, $host);
    }

    /**
     * @throws InvalidBackupDestinationException when the decoded bytes are not UTF-8
     */
    private function decodePath(int $position, BackupDestinationType $destinationType, string $encodedPath): string
    {
        $decodedPath = rawurldecode($encodedPath);
        if (!mb_check_encoding($decodedPath, 'UTF-8')) {
            throw InvalidBackupDestinationException::pathIsNotUtf8($position, $destinationType);
        }

        return $decodedPath;
    }

    private function parsePathStyle(int $position, ?string $configuredPathStyle, bool $defaultPathStyle): bool
    {
        return match ($configuredPathStyle) {
            null => $defaultPathStyle,
            'true' => true,
            'false' => false,
            default => throw InvalidBackupDestinationException::invalidPathStyle($position),
        };
    }
}
