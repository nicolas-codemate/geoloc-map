<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\BackupDestinationType;
use App\Enum\DocumentationSection;
use InvalidArgumentException;
use LogicException;

/**
 * The messages never quote the entry: it holds a password or a secret.
 */
class InvalidBackupDestinationException extends InvalidArgumentException implements ConfigurationErrorInterface
{
    private const string EXPECTED_FORMATS = 'Expected formats: "sftp://user:password@host:22/path", "sftp://user@host/path?private_key=/absolute/path/to/key", "s3://access-key-id:secret@bucket/prefix?region=eu-west-3", or "s3://access-key-id:secret@bucket/prefix?endpoint=https://s3.example.com" for an S3-compatible storage.';

    public static function malformed(int $position): self
    {
        return self::forEntry($position, sprintf(
            'it is not a valid URL. Percent-encode the reserved characters of a user name, a password or a secret (for example "/" as %%2F, "@" as %%40, "#" as %%23, "?" as %%3F). %s',
            self::EXPECTED_FORMATS,
        ));
    }

    public static function notExactlyOneAtSign(int $position): self
    {
        return self::forEntry($position, 'it holds no "@", or more than one. An entry holds exactly one, between the credentials and the host. Separate two destinations with a space or a line break, not with a comma or a semicolon. Write an "@" inside a value as %40.');
    }

    public static function unknownScheme(int $position, string $scheme): self
    {
        $destinationTypesConfiguredByUrl = array_filter(
            BackupDestinationType::cases(),
            static fn (BackupDestinationType $destinationType): bool => $destinationType->isConfiguredByUrl(),
        );
        $acceptedSchemes = array_map(
            static fn (BackupDestinationType $destinationType): string => $destinationType->value,
            $destinationTypesConfiguredByUrl,
        );

        return self::forEntry($position, sprintf(
            'unknown scheme "%s", accepted: %s. %s',
            $scheme,
            implode(', ', $acceptedSchemes),
            self::EXPECTED_FORMATS,
        ));
    }

    public static function missingPart(int $position, BackupDestinationType $destinationType, string $missingPartDescription): self
    {
        return self::forEntry($position, sprintf('%s is missing (%s). %s', $missingPartDescription, $destinationType->value, self::EXPECTED_FORMATS));
    }

    public static function invalidHost(int $position, BackupDestinationType $destinationType): self
    {
        $describedHost = match ($destinationType) {
            BackupDestinationType::Sftp => 'the host',
            BackupDestinationType::S3 => 'the bucket name',
            BackupDestinationType::Email => throw new LogicException('An e-mail destination is not configured by URL.'),
        };

        return self::forEntry($position, sprintf(
            '%s is neither a name made of letters, digits, ".", "-" and "_", nor an IPv6 address between brackets (%s).',
            $describedHost,
            $destinationType->value,
        ));
    }

    public static function rootPath(int $position): self
    {
        return self::forEntry($position, 'the path is "/" (sftp). Give a directory of its own, such as "/backups/geoloc-map": the backups of the directory are rotated.');
    }

    public static function pathIsNotUtf8(int $position, BackupDestinationType $destinationType): self
    {
        return self::forEntry($position, sprintf('the path decodes to bytes that are not UTF-8 (%s). Percent-encode only UTF-8 characters, such as "%%C3%%A9" for "é".', $destinationType->value));
    }

    public static function portOnBucket(int $position): self
    {
        return self::forEntry($position, 'a port follows the bucket name (s3). Give the port in the endpoint parameter, such as "endpoint=http://storage.example.com:9000".');
    }

    public static function passwordAndPrivateKey(int $position): self
    {
        return self::forEntry($position, 'both a password and the private_key parameter are given (sftp). Give one of them.');
    }

    public static function passphraseWithoutPrivateKey(int $position): self
    {
        return self::forEntry($position, 'the passphrase parameter is given without the private_key parameter (sftp).');
    }

    public static function relativePrivateKeyPath(int $position): self
    {
        return self::forEntry($position, 'the private_key parameter is not an absolute path (sftp). Give the path of the key file inside the container, such as "/run/secrets/geoloc-sftp-key".');
    }

    public static function missingRegion(int $position): self
    {
        return self::forEntry($position, 'the region parameter is missing (s3). It is required without the endpoint parameter, such as "region=eu-west-3" for Amazon S3.');
    }

    public static function invalidRegion(int $position): self
    {
        return self::forEntry($position, 'the region parameter holds a character other than lowercase letters, digits and "-" (s3), such as "region=eu-west-3".');
    }

    public static function invalidEndpoint(int $position): self
    {
        return self::forEntry($position, 'the endpoint parameter is not an http or https URL without a user name and password (s3), such as "endpoint=https://s3.fr-par.scw.cloud".');
    }

    public static function invalidPathStyle(int $position): self
    {
        return self::forEntry($position, 'the path_style parameter is neither "true" nor "false" (s3).');
    }

    /**
     * The key is not quoted: it may be the end of a passphrase whose "&" was not percent-encoded.
     *
     * @param list<string> $acceptedQueryKeys
     */
    public static function unknownQueryKey(int $position, BackupDestinationType $destinationType, array $acceptedQueryKeys): self
    {
        return self::forEntry($position, sprintf(
            'a query parameter is unknown (%s), accepted: %s. Percent-encode a "&" or a "=" inside a value.',
            $destinationType->value,
            implode(', ', $acceptedQueryKeys),
        ));
    }

    public static function queryParameterWithoutValue(int $position): self
    {
        return self::forEntry($position, 'a query parameter has no "=" sign. Percent-encode a "&" inside a value.');
    }

    public static function emptyQueryValue(int $position, string $queryKey): self
    {
        return self::forEntry($position, sprintf('the %s parameter is empty.', $queryKey));
    }

    public static function repeatedQueryKey(int $position, string $queryKey): self
    {
        return self::forEntry($position, sprintf('the %s parameter is given twice.', $queryKey));
    }

    public static function duplicateDestination(int $firstPosition, int $secondPosition, string $destinationDescription): self
    {
        return new self(sprintf(
            'GEOLOC_BACKUP_DESTINATIONS entries %d and %d point to the same place (%s). Remove one of them. %s',
            $firstPosition,
            $secondPosition,
            $destinationDescription,
            self::documentationPointer(),
        ));
    }

    private static function forEntry(int $position, string $reason): self
    {
        return new self(sprintf('GEOLOC_BACKUP_DESTINATIONS entry %d: %s %s', $position, $reason, self::documentationPointer()));
    }

    private static function documentationPointer(): string
    {
        return sprintf('See %s.', DocumentationSection::CopiesOutsideTheServer->pointer());
    }
}
