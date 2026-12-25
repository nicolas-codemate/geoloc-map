<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\BackupDestinationType;
use App\Enum\DocumentationSection;
use App\Exception\InvalidBackupDestinationException;
use App\Exception\InvalidBackupEmailConfigurationException;
use App\Model\BackupDestination;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use App\Service\ConfiguredBackupDestinations;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfiguredBackupDestinationsTest extends TestCase
{
    private const string USER_NAME = 'geolocBackupUser';

    private const string PASSWORD = 'Pa55wordValue';

    private const string ACCESS_KEY_ID = 'AKIAEXAMPLEKEYID';

    private const string SECRET_ACCESS_KEY = 'S3cretAccessValue';

    private const string PASSPHRASE = 'Pa55phraseValue';

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyConfigurationProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces and newlines only' => [" \n\t "];
    }

    #[DataProvider('emptyConfigurationProvider')]
    public function testEmptyVariableGivesNoDestination(string $configuredDestinations): void
    {
        $this->assertSame([], (new ConfiguredBackupDestinations($configuredDestinations, ConfiguredBackupEmailDestinationBuilder::buildInactive()))->resolve());
    }

    public function testSftpDestinationWithPasswordIsParsed(): void
    {
        $destination = $this->resolveSingleDestination(sprintf('sftp://%s:%s@backup.example.com:2222/srv/geoloc-backups/', self::USER_NAME, self::PASSWORD));

        $this->assertSame(1, $destination->position);
        $this->assertSame(BackupDestinationType::Sftp, $destination->type);
        $this->assertSame('backup.example.com:2222', $destination->displayedHost);
        $this->assertSame('/srv/geoloc-backups', $destination->displayedPath);
        $this->assertSame('sftp://backup.example.com:2222/srv/geoloc-backups', $destination->describe());

        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(SftpConnectionSettings::class, $connectionSettings);
        $this->assertSame('backup.example.com', $connectionSettings->host);
        $this->assertSame(2222, $connectionSettings->port);
        $this->assertSame(self::USER_NAME, $connectionSettings->username);
        $this->assertSame(self::PASSWORD, $connectionSettings->password);
        $this->assertNull($connectionSettings->privateKeyPath);
        $this->assertNull($connectionSettings->privateKeyPassphrase);
        $this->assertNull($connectionSettings->hostFingerprint);
        $this->assertSame('/srv/geoloc-backups', $connectionSettings->rootPath);
    }

    public function testSftpDestinationWithAPrivateKeyPathIsAcceptedWithoutReadingTheFile(): void
    {
        $missingPrivateKeyPath = '/run/secrets/geoloc-sftp-key-that-does-not-exist';
        $this->assertFileDoesNotExist($missingPrivateKeyPath);

        $destination = $this->resolveSingleDestination(sprintf(
            'sftp://%s@backup.example.com/backups?private_key=%s&passphrase=%s&host_fingerprint=SHA256:nThbg6kXUpJWGl7E1IGOCspRomTxdCARLviKw6E5SY8',
            self::USER_NAME,
            $missingPrivateKeyPath,
            self::PASSPHRASE,
        ));

        $this->assertSame('sftp://backup.example.com:22/backups', $destination->describe());

        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(SftpConnectionSettings::class, $connectionSettings);
        $this->assertSame(22, $connectionSettings->port);
        $this->assertNull($connectionSettings->password);
        $this->assertSame($missingPrivateKeyPath, $connectionSettings->privateKeyPath);
        $this->assertSame(self::PASSPHRASE, $connectionSettings->privateKeyPassphrase);
        $this->assertSame('SHA256:nThbg6kXUpJWGl7E1IGOCspRomTxdCARLviKw6E5SY8', $connectionSettings->hostFingerprint);
    }

    public function testPercentEncodedCharactersAreDecodedAndAPlusSignIsKept(): void
    {
        $destination = $this->resolveSingleDestination('sftp://backup%40site@backup.example.com/my%20backups?private_key=%2Fkeys%2Fid&passphrase=x%26y%3Dz+w');
        $this->assertInstanceOf(SftpConnectionSettings::class, $destination->connectionSettings);
        $this->assertSame('backup@site', $destination->connectionSettings->username);
        $this->assertSame('/my backups', $destination->connectionSettings->rootPath);
        $this->assertSame('/keys/id', $destination->connectionSettings->privateKeyPath);
        $this->assertSame('x&y=z+w', $destination->connectionSettings->privateKeyPassphrase);

        $passwordDestination = $this->resolveSingleDestination('sftp://user:a%2Fb+c%40d%23e@backup.example.com/backups');
        $this->assertInstanceOf(SftpConnectionSettings::class, $passwordDestination->connectionSettings);
        $this->assertSame('a/b+c@d#e', $passwordDestination->connectionSettings->password);
    }

    public function testAmazonS3DestinationIsParsed(): void
    {
        $destination = $this->resolveSingleDestination(sprintf('s3://%s:wJalr%%2FK7MDENG%%2Bbxyz+%s@my-bucket/geoloc/prod/?region=eu-west-3', self::ACCESS_KEY_ID, self::SECRET_ACCESS_KEY));

        $this->assertSame(BackupDestinationType::S3, $destination->type);
        $this->assertSame('s3.eu-west-3.amazonaws.com', $destination->displayedHost);
        $this->assertSame('/my-bucket/geoloc/prod', $destination->displayedPath);
        $this->assertSame('s3://s3.eu-west-3.amazonaws.com/my-bucket/geoloc/prod', $destination->describe());

        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(S3ConnectionSettings::class, $connectionSettings);
        $this->assertSame('my-bucket', $connectionSettings->bucket);
        $this->assertSame('geoloc/prod', $connectionSettings->prefix);
        $this->assertSame('eu-west-3', $connectionSettings->region);
        $this->assertNull($connectionSettings->endpoint);
        $this->assertFalse($connectionSettings->usesPathStyleEndpoint);
        $this->assertSame(self::ACCESS_KEY_ID, $connectionSettings->accessKeyId);
        $this->assertSame('wJalr/K7MDENG+bxyz+' . self::SECRET_ACCESS_KEY, $connectionSettings->secretAccessKey);
    }

    public function testS3CompatibleDestinationDefaultsToPathStyleAndAnExplicitRegion(): void
    {
        $destination = $this->resolveSingleDestination(sprintf('s3://%s:%s@backups?endpoint=http://s3mock:9090', self::ACCESS_KEY_ID, self::SECRET_ACCESS_KEY));

        $this->assertSame('s3://s3mock:9090/backups', $destination->describe());

        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(S3ConnectionSettings::class, $connectionSettings);
        $this->assertSame('', $connectionSettings->prefix);
        $this->assertSame('us-east-1', $connectionSettings->region);
        $this->assertSame('http://s3mock:9090', $connectionSettings->endpoint);
        $this->assertTrue($connectionSettings->usesPathStyleEndpoint);
    }

    public function testS3CompatibleDestinationKeepsAGivenRegionAndPathStyle(): void
    {
        $destination = $this->resolveSingleDestination(sprintf(
            's3://%s:%s@backups/geoloc?endpoint=https%%3A%%2F%%2Fs3.fr-par.scw.cloud&region=fr-par&path_style=false',
            self::ACCESS_KEY_ID,
            self::SECRET_ACCESS_KEY,
        ));

        $this->assertSame('s3://s3.fr-par.scw.cloud/backups/geoloc', $destination->describe());

        $connectionSettings = $destination->connectionSettings;
        $this->assertInstanceOf(S3ConnectionSettings::class, $connectionSettings);
        $this->assertSame('fr-par', $connectionSettings->region);
        $this->assertSame('https://s3.fr-par.scw.cloud', $connectionSettings->endpoint);
        $this->assertFalse($connectionSettings->usesPathStyleEndpoint);
    }

    public function testSeveralEntriesSeparatedBySpacesAndNewlinesKeepTheirPositions(): void
    {
        $configuredDestinations = sprintf(
            "  sftp://%s:%s@first.example.com/backups \n\n s3://%s:%s@bucket?region=eu-west-3\n\tsftp://%s:%s@second.example.com/backups\n",
            self::USER_NAME,
            self::PASSWORD,
            self::ACCESS_KEY_ID,
            self::SECRET_ACCESS_KEY,
            self::USER_NAME,
            self::PASSWORD,
        );

        $destinations = (new ConfiguredBackupDestinations($configuredDestinations, ConfiguredBackupEmailDestinationBuilder::buildInactive()))->resolve();

        $this->assertSame([1, 2, 3], array_map(static fn (BackupDestination $destination): int => $destination->position, $destinations));
        $this->assertSame(
            ['sftp://first.example.com:22/backups', 's3://s3.eu-west-3.amazonaws.com/bucket', 'sftp://second.example.com:22/backups'],
            array_map(static fn (BackupDestination $destination): string => $destination->describe(), $destinations),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedEntryProvider(): iterable
    {
        $sftpCredentials = self::USER_NAME . ':' . self::PASSWORD;
        $s3Credentials = self::ACCESS_KEY_ID . ':' . self::SECRET_ACCESS_KEY;
        $sftpUserName = self::USER_NAME;
        $passphrase = self::PASSPHRASE;

        yield 'reserved character not percent-encoded' => ["sftp://{$sftpUserName}:Pa55/wordValue@backup.example.com/backups", 'entry 1: it is not a valid URL'];
        yield 'no credentials' => ['sftp://backup.example.com/backups', 'entry 1: it holds no "@", or more than one.'];
        yield 'no scheme' => ["{$s3Credentials}@bucket/prefix", 'entry 1: it is not a valid URL'];
        yield 'fragment' => ["sftp://{$sftpCredentials}@backup.example.com/backups#Pa55wordValue", 'entry 1: it is not a valid URL'];
        yield 'unknown scheme' => ["ftp://{$sftpCredentials}@backup.example.com/backups", 'entry 1: unknown scheme "ftp", accepted: sftp, s3.'];
        yield 'e-mail scheme' => ["email://{$sftpCredentials}@backup.example.com", 'entry 1: unknown scheme "email", accepted: sftp, s3.'];
        yield 'sftp without user name' => ['sftp://:' . self::PASSWORD . '@backup.example.com/backups', 'entry 1: the user name is missing (sftp).'];
        yield 'sftp without password nor private key' => ["sftp://{$sftpUserName}@backup.example.com/backups", 'entry 1: the password or the private_key parameter is missing (sftp).'];
        yield 'sftp with password and private key' => ["sftp://{$sftpCredentials}@backup.example.com/backups?private_key=/run/secrets/key", 'entry 1: both a password and the private_key parameter are given (sftp).'];
        yield 'sftp passphrase without private key' => ["sftp://{$sftpCredentials}@backup.example.com/backups?passphrase={$passphrase}", 'entry 1: the passphrase parameter is given without the private_key parameter (sftp).'];
        yield 'sftp relative private key path' => ["sftp://{$sftpUserName}@backup.example.com/backups?private_key=keys/id_ed25519", 'entry 1: the private_key parameter is not an absolute path (sftp).'];
        yield 'sftp without path' => ["sftp://{$sftpCredentials}@backup.example.com", 'entry 1: the path is missing (sftp).'];
        yield 'sftp root path' => ["sftp://{$sftpCredentials}@backup.example.com/", 'entry 1: the path is "/" (sftp).'];
        yield 'sftp path with an at sign that is not percent-encoded' => ["sftp://{$sftpCredentials}@backup.example.com/backups/{$sftpUserName}@site", 'entry 1: it holds no "@", or more than one.'];
        yield 'sftp path that is not UTF-8' => ["sftp://{$sftpCredentials}@backup.example.com/backups%FF", 'entry 1: the path decodes to bytes that are not UTF-8 (sftp).'];
        yield 'sftp unknown query key' => ["sftp://{$sftpCredentials}@backup.example.com/backups?region=eu-west-3", 'entry 1: a query parameter is unknown (sftp), accepted: private_key, passphrase, host_fingerprint.'];
        yield 'sftp passphrase with a raw ampersand' => ["sftp://{$sftpUserName}@backup.example.com/backups?private_key=/run/secrets/key&passphrase=Pa55&phraseValue=1", 'entry 1: a query parameter is unknown (sftp)'];
        yield 'sftp query parameter without equal sign' => ["sftp://{$sftpUserName}@backup.example.com/backups?private_key=/run/secrets/key&passphrase=Pa55&phraseValue", 'entry 1: a query parameter has no "=" sign.'];
        yield 'sftp repeated query key' => ["sftp://{$sftpUserName}@backup.example.com/backups?private_key=/a&private_key=/b", 'entry 1: the private_key parameter is given twice.'];
        yield 'sftp empty query value' => ["sftp://{$sftpCredentials}@backup.example.com/backups?host_fingerprint=", 'entry 1: the host_fingerprint parameter is empty.'];
        yield 's3 without access key id' => ['s3://:' . self::SECRET_ACCESS_KEY . '@bucket?region=eu-west-3', 'entry 1: the access key id is missing (s3).'];
        yield 's3 without secret access key' => ['s3://' . self::ACCESS_KEY_ID . '@bucket?region=eu-west-3', 'entry 1: the secret access key is missing (s3).'];
        yield 's3 without region nor endpoint' => ["s3://{$s3Credentials}@bucket/prefix", 'entry 1: the region parameter is missing (s3).'];
        yield 's3 prefix that is not UTF-8' => ["s3://{$s3Credentials}@bucket/prefix%FF?region=eu-west-3", 'entry 1: the path decodes to bytes that are not UTF-8 (s3).'];
        yield 's3 region with upper case letters' => ["s3://{$s3Credentials}@bucket?region=EU-WEST-3", 'entry 1: the region parameter holds a character other than lowercase letters, digits and "-" (s3)'];
        yield 's3 port after the bucket' => ["s3://{$s3Credentials}@bucket:9000?region=eu-west-3", 'entry 1: a port follows the bucket name (s3).'];
        yield 's3 endpoint with another scheme' => ["s3://{$s3Credentials}@bucket?endpoint=ftp://storage.example.com", 'entry 1: the endpoint parameter is not an http or https URL'];
        yield 's3 endpoint with user info' => ["s3://{$s3Credentials}@bucket?endpoint=https://" . self::ACCESS_KEY_ID . ':' . self::SECRET_ACCESS_KEY . '@storage.example.com', 'entry 1: it holds no "@", or more than one.'];
        yield 's3 endpoint with percent-encoded user info' => ["s3://{$s3Credentials}@bucket?endpoint=https://" . self::ACCESS_KEY_ID . ':' . self::SECRET_ACCESS_KEY . '%40storage.example.com', 'entry 1: the endpoint parameter is not an http or https URL'];
        yield 's3 endpoint that is not a URL' => ["s3://{$s3Credentials}@bucket?endpoint=storage.example.com", 'entry 1: the endpoint parameter is not an http or https URL'];
        yield 's3 invalid path style' => ["s3://{$s3Credentials}@bucket?endpoint=http://s3mock:9090&path_style=yes", 'entry 1: the path_style parameter is neither "true" nor "false" (s3).'];
        yield 's3 unknown query key' => ["s3://{$s3Credentials}@bucket?region=eu-west-3&private_key=/key", 'entry 1: a query parameter is unknown (s3), accepted: region, endpoint, path_style.'];
        yield 'error in the second entry' => ["sftp://{$sftpCredentials}@backup.example.com/backups ftp://{$sftpCredentials}@backup.example.com/backups", 'entry 2: unknown scheme "ftp"'];
    }

    #[DataProvider('refusedEntryProvider')]
    public function testRefusedEntryIsNamedByItsPositionWithoutItsCredentials(string $configuredDestinations, string $expectedMessagePart): void
    {
        $refusalMessage = $this->resolveAndCatchRefusalMessage($configuredDestinations);

        $this->assertStringStartsWith('GEOLOC_BACKUP_DESTINATIONS entry ', $refusalMessage);
        $this->assertStringContainsString($expectedMessagePart, $refusalMessage);
        $this->assertStringContainsString(DocumentationSection::CopiesOutsideTheServer->pointer(), $refusalMessage);
        $this->assertMessageHoldsNoCredential($refusalMessage);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entriesJoinedWithoutASpaceProvider(): iterable
    {
        $sftpCredentials = self::USER_NAME . ':' . self::PASSWORD;
        $s3Credentials = self::ACCESS_KEY_ID . ':' . self::SECRET_ACCESS_KEY;
        $sftpUserName = self::USER_NAME;
        $secondSftpEntry = "sftp://{$sftpCredentials}@other.example.com/backups";
        $secondS3Entry = "s3://{$s3Credentials}@other-bucket/prefix?region=eu-west-3";

        yield 'sftp path then a comma' => ["sftp://{$sftpCredentials}@backup.example.com/backups,{$secondSftpEntry}"];
        yield 'sftp path then a semicolon' => ["sftp://{$sftpCredentials}@backup.example.com/backups;{$secondSftpEntry}"];
        yield 'sftp path then a vertical bar' => ["sftp://{$sftpCredentials}@backup.example.com/backups|{$secondSftpEntry}"];
        yield 'sftp host then a comma' => ["sftp://{$sftpCredentials}@backup.example.com,{$secondSftpEntry}"];
        yield 'sftp private key then a comma' => ["sftp://{$sftpUserName}@backup.example.com/backups?private_key=/run/secrets/key,{$secondSftpEntry}"];
        yield 'sftp passphrase then a comma' => ["sftp://{$sftpUserName}@backup.example.com/backups?private_key=/run/secrets/key&passphrase=word,{$secondSftpEntry}"];
        yield 'sftp host fingerprint then a comma' => ["sftp://{$sftpCredentials}@backup.example.com/backups?host_fingerprint=SHA256:abc,{$secondSftpEntry}"];
        yield 's3 bucket then a comma' => ["s3://{$s3Credentials}@bucket,{$secondS3Entry}"];
        yield 's3 prefix then a comma' => ["s3://{$s3Credentials}@bucket/prefix,{$secondSftpEntry}?region=eu-west-3"];
        yield 's3 region then a comma' => ["s3://{$s3Credentials}@bucket/prefix?region=eu-west-3,{$secondSftpEntry}"];
        yield 's3 region then a semicolon' => ["s3://{$s3Credentials}@bucket/prefix?region=eu-west-3;{$secondS3Entry}"];
        yield 's3 endpoint then a comma' => ["s3://{$s3Credentials}@bucket?endpoint=https://storage.example.com,{$secondSftpEntry}"];
        yield 's3 endpoint with a port then a comma' => ["s3://{$s3Credentials}@bucket?endpoint=http://storage.example.com:9000,{$secondSftpEntry}"];
        yield 's3 endpoint with a path then a comma' => ["s3://{$s3Credentials}@bucket?endpoint=https://storage.example.com/storage/v1/s3,{$secondSftpEntry}"];
    }

    #[DataProvider('entriesJoinedWithoutASpaceProvider')]
    public function testTwoEntriesJoinedWithoutASpaceAreRefusedWithoutQuotingThem(string $configuredDestinations): void
    {
        $refusalMessage = $this->resolveAndCatchRefusalMessage($configuredDestinations);

        $this->assertStringStartsWith(
            'GEOLOC_BACKUP_DESTINATIONS entry 1: it holds no "@", or more than one. An entry holds exactly one, between the credentials and the host. Separate two destinations with a space or a line break, not with a comma or a semicolon. Write an "@" inside a value as %40.',
            $refusalMessage,
        );
        $this->assertMessageHoldsNoCredential($refusalMessage);
        $this->assertStringNotContainsString('other.example.com', $refusalMessage);
        $this->assertStringNotContainsString('other-bucket', $refusalMessage);
    }

    public function testASecondEntryJoinedAfterAPrivateKeyPathIsRefusedWithoutItsSecret(): void
    {
        $refusalMessage = $this->resolveAndCatchRefusalMessage('sftp://u@h/p?private_key=/k,sftp://u2:secret@h2/p2');

        $this->assertStringStartsWith('GEOLOC_BACKUP_DESTINATIONS entry 1: it holds no "@", or more than one.', $refusalMessage);
        $this->assertStringNotContainsString('secret', $refusalMessage);
    }

    public function testMalformedEntryExplainsPercentEncoding(): void
    {
        $refusalMessage = $this->resolveAndCatchRefusalMessage('sftp://user:pa/ss@backup.example.com/backups');

        $this->assertStringContainsString('"/" as %2F, "@" as %40', $refusalMessage);
        $this->assertStringContainsString('"sftp://user:password@host:22/path"', $refusalMessage);
    }

    public function testUnknownQueryKeyIsNotQuotedSinceItMayBeTheEndOfAPassphrase(): void
    {
        $refusalMessage = $this->resolveAndCatchRefusalMessage('sftp://user@backup.example.com/backups?private_key=/run/secrets/key&passphrase=Start&EndOfPassphrase=1');

        $this->assertStringNotContainsString('EndOfPassphrase', $refusalMessage);
        $this->assertStringNotContainsString('Start', $refusalMessage);
    }

    public function testTwoEntriesPointingToTheSamePlaceAreRefusedWithBothPositions(): void
    {
        $configuredDestinations = sprintf(
            'sftp://%s:%s@backup.example.com/backups s3://%s:%s@bucket?region=eu-west-3 sftp://other:%s@backup.example.com:22/backups/',
            self::USER_NAME,
            self::PASSWORD,
            self::ACCESS_KEY_ID,
            self::SECRET_ACCESS_KEY,
            self::PASSWORD,
        );

        $refusalMessage = $this->resolveAndCatchRefusalMessage($configuredDestinations);

        $this->assertStringStartsWith('GEOLOC_BACKUP_DESTINATIONS entries 1 and 3 point to the same place (sftp://backup.example.com:22/backups). Remove one of them.', $refusalMessage);
        $this->assertMessageHoldsNoCredential($refusalMessage);
    }

    public function testEmailDestinationIsAppendedAfterTheUrlEntriesWithTheNextPosition(): void
    {
        $configuredDestinations = sprintf(
            'sftp://%s:%s@backup.example.com/backups s3://%s:%s@bucket?region=eu-west-3',
            self::USER_NAME,
            self::PASSWORD,
            self::ACCESS_KEY_ID,
            self::SECRET_ACCESS_KEY,
        );
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('b@example.com a@example.com', 'sender@example.com');

        $destinations = (new ConfiguredBackupDestinations($configuredDestinations, $configuredBackupEmailDestination))->resolve();

        $this->assertCount(3, $destinations);
        $this->assertSame([BackupDestinationType::Sftp, BackupDestinationType::S3, BackupDestinationType::Email], array_map(static fn (BackupDestination $destination): BackupDestinationType => $destination->type, $destinations));
        $this->assertSame(3, $destinations[2]->position);
        $this->assertSame('email://a@example.com,b@example.com', $destinations[2]->describe());
    }

    public function testEmailDestinationAloneGetsTheFirstPosition(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', 'sender@example.com');

        $destinations = (new ConfiguredBackupDestinations('', $configuredBackupEmailDestination))->resolve();

        $this->assertCount(1, $destinations);
        $this->assertSame(1, $destinations[0]->position);
    }

    public function testEmailDestinationErrorIsRaisedByResolve(): void
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build('a@example.com', '');

        $this->expectException(InvalidBackupEmailConfigurationException::class);

        (new ConfiguredBackupDestinations('', $configuredBackupEmailDestination))->resolve();
    }

    private function resolveSingleDestination(string $configuredDestinations): BackupDestination
    {
        $destinations = (new ConfiguredBackupDestinations($configuredDestinations, ConfiguredBackupEmailDestinationBuilder::buildInactive()))->resolve();
        $this->assertCount(1, $destinations);

        return $destinations[0];
    }

    private function resolveAndCatchRefusalMessage(string $configuredDestinations): string
    {
        try {
            (new ConfiguredBackupDestinations($configuredDestinations, ConfiguredBackupEmailDestinationBuilder::buildInactive()))->resolve();
        } catch (InvalidBackupDestinationException $refusal) {
            $this->assertStringNotContainsString("\n", $refusal->getMessage());

            return $refusal->getMessage();
        }

        $this->fail('The configured destinations were accepted.');
    }

    private function assertMessageHoldsNoCredential(string $refusalMessage): void
    {
        foreach ([self::USER_NAME, self::PASSWORD, self::ACCESS_KEY_ID, self::SECRET_ACCESS_KEY, self::PASSPHRASE, 'Pa55', 'phraseValue'] as $credential) {
            $this->assertStringNotContainsString($credential, $refusalMessage);
        }
    }
}
