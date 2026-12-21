<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\DocumentationSection;
use App\Service\DataDirectoryMountCheck;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Tests\Unit\Security\AdministratorPasswordHashTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

class PrepareConfigurationStorageModeCommandTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string BACKUP_DESTINATION_PASSWORD = 'Destination-Pa55word';

    private const string MAILER_PASSWORD = 'Mailer-Pa55word';

    private const string VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    /** @var list<string> */
    private array $mountInfoFilePaths = [];

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove($this->mountInfoFilePaths);
        $this->mountInfoFilePaths = [];
        $this->removeTemporarySqliteDatabase();
    }

    public function testJsonModePrintsJsonAndDoesNotCreateTheDataDirectory(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('json');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModePrintsDatabaseAndCreatesTheDataDirectory(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertDirectoryExists($dataDirectory);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyDataDirectoryProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['  '];
    }

    #[DataProvider('emptyDataDirectoryProvider')]
    public function testJsonModeIgnoresAnEmptyDataDirectory(string $emptyDataDirectory): void
    {
        $this->useMissingDataDirectory('json');
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $emptyDataDirectory);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseModeRefusesAnEmptyDataDirectory(): void
    {
        $this->useMissingDataDirectory('database');
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', '');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('Environment variable "GEOLOC_DATA_DIR" must be a path, got an empty value.', $errorOutput);
    }

    public function testDatabaseModeReportsADataDirectoryThatCannotBeCreatedWithoutQuotingTheFilesystemError(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        mkdir($dataDirectory);
        $fileInPlaceOfAParentDirectory = $dataDirectory . '/not-a-directory';
        touch($fileInPlaceOfAParentDirectory);
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $fileInPlaceOfAParentDirectory . '/data');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_DATA_DIR cannot be created', $errorOutput);
        $this->assertStringNotContainsString('not-a-directory', $errorOutput);
    }

    public function testUnknownStorageModeFailsWithTheAcceptedValues(): void
    {
        $this->useMissingDataDirectory('sqlite');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('Invalid value "sqlite" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.', $errorOutput);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function storageModeHoldingAngleBracketsProvider(): iterable
    {
        yield 'angle brackets' => ['<sqlite>'];
        yield 'console tag' => ['<error>x</error>'];
    }

    #[DataProvider('storageModeHoldingAngleBracketsProvider')]
    public function testUnknownStorageModeHoldingAngleBracketsIsPrintedAsTyped(string $storageModeHoldingAngleBrackets): void
    {
        $this->useMissingDataDirectory($storageModeHoldingAngleBrackets);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString(sprintf('Invalid value "%s" for GEOLOC_CONFIG_STORAGE.', $storageModeHoldingAngleBrackets), $errorOutput);
    }

    /**
     * A null key means the variable is not set at all.
     *
     * @return iterable<string, array{?string}>
     */
    public static function missingEncryptionKeyProvider(): iterable
    {
        yield 'removed' => [null];
        yield 'empty' => [''];
        yield 'blank' => ['   '];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedEncryptionKeyProvider(): iterable
    {
        yield '42 characters decoding to 31 bytes' => ['EIrQWNt_V4gzuzXBE2Z-GddNCD9oxmiuOwl1fyMpbA'];
        yield '44 characters decoding to 33 bytes' => ['_6xWdlKEgFjHQP07LJLBPuwIy5LbY64nDos2EUPqIYhm'];
        yield 'standard base64 with padding' => ['gktr+gG6B3EhoHg651MiDBZQnOFcHTv0Ckcp5j/7BYg='];
        yield 'surrounded by spaces' => [' gktrZgG6B3EhoHg651MiDBZQnOFcHTv0Ckcp5jI7BYg '];
        yield 'not base64' => ['not a key!'];
    }

    #[DataProvider('missingEncryptionKeyProvider')]
    public function testDatabaseModeWithoutKeyNorPasswordHashStartsNotConfiguredYet(?string $missingEncryptionKey): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->useEncryptionKey($missingEncryptionKey);

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertDirectoryExists($dataDirectory);
        $this->assertSame(
            'Not configured yet: no encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "' . $this->getEncryptionKeyFilePath() . '", and no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. No map is served. To set the key and the administrator password, open the "Setup address" printed in the logs of the web container (see ' . DocumentationSection::NotConfiguredYet->pointer() . ').' . "\n",
            $commandTester->getErrorOutput(),
        );
    }

    public function testDatabaseModeWithAValidKeyFileAndNoPasswordHashOnlyReportsTheDisabledAdministration(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::VALID_ENCRYPTION_KEY . "\n");

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertSame(
            'Administration disabled: no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. The maps are served. To set the administrator password, open the "Setup address" printed in the logs of the web container (see ' . DocumentationSection::NotConfiguredYet->pointer() . ').' . "\n",
            $commandTester->getErrorOutput(),
        );
    }

    public function testDatabaseModeWithAKeyVariableAndNoPasswordHashReportsTheDisabledAdministrationWithoutSetupAddress(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceEncryptionKeyEnvironmentValue(self::VALID_ENCRYPTION_KEY);

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertSame(
            'Administration disabled: no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. The maps are served. With the key in GEOLOC_ENCRYPTION_KEY, no setup address is printed: to enable the administration, set ADMIN_PASSWORD_HASH (see ' . DocumentationSection::NotConfiguredYet->pointer() . ').' . "\n",
            $commandTester->getErrorOutput(),
        );
    }

    public function testDatabaseModeWithAStoredPasswordHashAndNoKeyReportsTheMissingKeyOnly(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->storeAdministratorPasswordHashInFreshBase(self::hashAdminPassword());

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $errorOutput = $commandTester->getErrorOutput();
        $this->assertMatchesRegularExpression('/\A[^\n]+\n\z/', $errorOutput);
        $this->assertStringStartsWith('Not configured yet: no encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "' . $this->getEncryptionKeyFilePath() . '".', $errorOutput);
        $this->assertStringNotContainsString('ADMIN_PASSWORD_HASH', $errorOutput);
    }

    public function testDatabaseModeWithAKeyFileAndAStoredPasswordHashIsConfiguredAndQuiet(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::VALID_ENCRYPTION_KEY);
        $this->storeAdministratorPasswordHashInFreshBase(self::hashAdminPassword());

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertSame('', $commandTester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedKeyFileContentsProvider(): iterable
    {
        yield '42 characters decoding to 31 bytes' => ['EIrQWNt_V4gzuzXBE2Z-GddNCD9oxmiuOwl1fyMpbA'];
        yield 'two line breaks' => [self::VALID_ENCRYPTION_KEY . "\n\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedKeyFileContentsProvider')]
    public function testDatabaseModeRefusesAMalformedKeyFileWithoutPrintingIt(string $malformedKeyFileContents): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        $keyFilePath = $this->writeEncryptionKeyFile($malformedKeyFileContents);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString(sprintf('The key file "%s" does not hold a valid key', $keyFilePath), $errorOutput);
        $trimmedKeyFileContents = trim($malformedKeyFileContents);
        if ('' !== $trimmedKeyFileContents) {
            $this->assertStringNotContainsString($trimmedKeyFileContents, $errorOutput);
        }
    }

    public function testDatabaseModeRefusesAnUnreadableKeyFile(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();
        mkdir($this->getEncryptionKeyFilePath());

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString(sprintf('The key file "%s" cannot be read', $this->getEncryptionKeyFilePath()), $errorOutput);
    }

    #[DataProviderExternal(AdministratorPasswordHashTest::class, 'malformedHashProvider')]
    public function testDatabaseModeRefusesAMalformedStoredPasswordHashWithoutPrintingIt(string $malformedHash): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->storeAdministratorPasswordHashInFreshBase($malformedHash);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('The administrator password hash stored in the "administrator_password" table', $errorOutput);
        $this->assertStringNotContainsString(trim($malformedHash), $errorOutput);
    }

    public function testDatabaseModeRefusesABaseFileThatIsNotASqliteBaseWithoutTheDriverMessage(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $databaseFilePath = $dataDirectory . '/geoloc-map.sqlite';
        file_put_contents($databaseFilePath, str_repeat('not a SQLite base ', 300));

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString(sprintf('The database "%s" cannot be read:', $databaseFilePath), $errorOutput);
        $this->assertStringNotContainsString('SQLSTATE', $errorOutput);
    }

    public function testDatabaseModeVariablesWinOverAMalformedKeyFileAndAMalformedStoredPasswordHash(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceEncryptionKeyEnvironmentValue(self::VALID_ENCRYPTION_KEY);
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->writeEncryptionKeyFile('not a key');
        $this->storeAdministratorPasswordHashInFreshBase('plain-password');

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertSame('', $commandTester->getErrorOutput());
    }

    public function testJsonModeReadsNeitherTheKeyFileNorTheStoredPasswordHash(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->storeAdministratorPasswordHashInFreshBase('plain-password');
        $this->setTestEnvironmentVariable('GEOLOC_CONFIG_STORAGE', 'json');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile('not a key');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
        $this->assertSame('', $commandTester->getErrorOutput());
    }

    public function testDatabaseModeWarnsWhenTheDataDirectoryIsNotAMountPoint(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing(['/', dirname($dataDirectory)]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertStringContainsString(
            sprintf('The data directory "%s" is not a mount point: replacing the container, as an update does, loses the base, the administrator password and the encryption key it holds.', $dataDirectory),
            $commandTester->getErrorOutput(),
        );
        $this->assertStringContainsString(DocumentationSection::DataDirectory->pointer(), $commandTester->getErrorOutput());
    }

    public function testDatabaseModeDoesNotWarnWhenTheDataDirectoryIsAMountPoint(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing(['/', $dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringNotContainsString('mount point', $commandTester->getErrorOutput());
    }

    public function testDatabaseModeDoesNotWarnWhenTheMountTableCannotBeRead(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');

        $commandTester = $this->runPrepareCommand($dataDirectory . '-missing-mountinfo');

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringNotContainsString('mount point', $commandTester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function keyFilePermissionsOpenToOtherUsersProvider(): iterable
    {
        yield 'readable by the other users' => [0o644];
        yield 'writable by the other users only' => [0o602];
        yield 'executable by the other users only' => [0o601];
    }

    #[DataProvider('keyFilePermissionsOpenToOtherUsersProvider')]
    public function testDatabaseModeWarnsWhenTheKeyFileIsOpenToOtherUsers(int $keyFilePermissions): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $keyFilePath = $this->writeEncryptionKeyFile(self::VALID_ENCRYPTION_KEY);
        chmod($keyFilePath, $keyFilePermissions);

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertStringContainsString(
            sprintf('The key file "%s" is open to other users of the server: run "chmod 600" on it', $keyFilePath),
            $commandTester->getErrorOutput(),
        );
        $this->assertStringNotContainsString(self::VALID_ENCRYPTION_KEY, $commandTester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function keyFilePermissionsClosedToOtherUsersProvider(): iterable
    {
        yield 'owner only' => [0o600];
        yield 'owner and group, as the ACL mask of the entrypoint shows it' => [0o660];
    }

    #[DataProvider('keyFilePermissionsClosedToOtherUsersProvider')]
    public function testDatabaseModeDoesNotWarnWhenTheKeyFileIsClosedToOtherUsers(int $keyFilePermissions): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $keyFilePath = $this->writeEncryptionKeyFile(self::VALID_ENCRYPTION_KEY);
        chmod($keyFilePath, $keyFilePermissions);

        $commandTester = $this->runPrepareCommand($this->writeMountInfoListing([$dataDirectory]));

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringNotContainsString('The key file', $commandTester->getErrorOutput());
    }

    #[DataProvider('malformedEncryptionKeyProvider')]
    public function testDatabaseModeRefusesAMalformedEncryptionKeyWithoutPrintingIt(string $malformedEncryptionKey): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->useEncryptionKey($malformedEncryptionKey);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY is not a valid key:', $errorOutput);
        $this->assertStringContainsString('php bin/console app:encryption:generate-key', $errorOutput);
        $this->assertStringContainsString(DocumentationSection::EncryptionKey->pointer(), $errorOutput);
        $this->assertStringNotContainsString(trim($malformedEncryptionKey), $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    #[DataProvider('missingEncryptionKeyProvider')]
    #[DataProvider('malformedEncryptionKeyProvider')]
    public function testJsonModeIgnoresAnInvalidEncryptionKey(?string $invalidEncryptionKey): void
    {
        $this->useMissingDataDirectory('json');
        $this->useEncryptionKey($invalidEncryptionKey);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseModeAcceptsARecognizedAdministratorPasswordHash(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
    }

    #[DataProviderExternal(AdministratorPasswordHashTest::class, 'blankHashProvider')]
    public function testDatabaseModeAcceptsABlankAdministratorPasswordHash(string $blankHash): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceAdminPasswordHashEnvironmentValue($blankHash);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
    }

    #[DataProviderExternal(AdministratorPasswordHashTest::class, 'malformedHashProvider')]
    public function testDatabaseModeRefusesAMalformedAdministratorPasswordHashWithoutPrintingIt(string $malformedHash): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceAdminPasswordHashEnvironmentValue($malformedHash);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('ADMIN_PASSWORD_HASH is not a password hash:', $errorOutput);
        $this->assertStringContainsString('security:hash-password', $errorOutput);
        $this->assertStringContainsString('single quotes', $errorOutput);
        $this->assertStringContainsString('"$$"', $errorOutput);
        $this->assertStringContainsString(DocumentationSection::PasswordHashDollarSign->pointer(), $errorOutput);
        $this->assertStringNotContainsString(trim($malformedHash), $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    #[DataProviderExternal(AdministratorPasswordHashTest::class, 'malformedHashProvider')]
    public function testJsonModeIgnoresAMalformedAdministratorPasswordHash(string $malformedHash): void
    {
        $this->useMissingDataDirectory('json');
        $this->replaceAdminPasswordHashEnvironmentValue($malformedHash);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseModeRefusesABackupRetentionCountBelowTwoBeforeCreatingTheDataDirectory(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupRetentionCountEnvironmentValue('1');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_BACKUP_RETENTION_COUNT is "1": a whole number of 2 or more is expected (default 30).', $errorOutput);

        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testJsonModeIgnoresAnInvalidBackupRetentionCount(): void
    {
        $this->useMissingDataDirectory('json');
        $this->replaceBackupRetentionCountEnvironmentValue('abc');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseModeRefusesAnUnknownBackupDestinationSchemeWithoutPrintingThePassword(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue('ftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com/backups');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertSame(
            'GEOLOC_BACKUP_DESTINATIONS entry 1: unknown scheme "ftp", accepted: sftp, s3. Expected formats: "sftp://user:password@host:22/path", "sftp://user@host/path?private_key=/absolute/path/to/key", "s3://access-key-id:secret@bucket/prefix?region=eu-west-3", or "s3://access-key-id:secret@bucket/prefix?endpoint=https://s3.example.com" for an S3-compatible storage. See docs/operations.md, section "Copies outside the server".' . "\n",
            $errorOutput,
        );
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModeRefusesAMalformedBackupDestinationWithoutQuotingIt(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $malformedBackupDestination = 'sftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '/with-slash@backup.example.com/backups';
        $this->replaceBackupDestinationsEnvironmentValue($malformedBackupDestination);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_BACKUP_DESTINATIONS entry 1: it is not a valid URL.', $errorOutput);
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
        $this->assertStringNotContainsString('backup-user', $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModeRefusesTwoBackupDestinationsJoinedByACommaWithoutPrintingThePassword(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue(
            'sftp://backup-user:first-password@backup.example.com/backups'
            . ','
            . 'sftp://other-user:' . self::BACKUP_DESTINATION_PASSWORD . '@archive.example.com/backups',
        );

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_BACKUP_DESTINATIONS entry 1: it holds no "@", or more than one. An entry holds exactly one, between the credentials and the host. Separate two destinations with a space or a line break, not with a comma or a semicolon.', $errorOutput);
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
        $this->assertStringNotContainsString('archive.example.com', $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModeRefusesTwoBackupDestinationsPointingToTheSamePlace(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue(
            'sftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com/backups'
            . "\n"
            . 'sftp://other-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com:22/backups/',
        );

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_BACKUP_DESTINATIONS entries 1 and 2 point to the same place (sftp://backup.example.com:22/backups).', $errorOutput);
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
    }

    public function testDatabaseModeAcceptsAPrivateKeyPathToAMissingFile(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $missingPrivateKeyPath = $dataDirectory . '-missing-private-key';
        $this->replaceBackupDestinationsEnvironmentValue('sftp://backup-user@backup.example.com/backups?private_key=' . $missingPrivateKeyPath);

        $commandTester = $this->runPrepareCommand();

        $this->assertFileDoesNotExist($missingPrivateKeyPath);
        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyBackupDestinationsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces and newlines only' => [" \n\t "];
    }

    #[DataProvider('emptyBackupDestinationsProvider')]
    public function testDatabaseModeAcceptsEmptyBackupDestinations(string $emptyBackupDestinations): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue($emptyBackupDestinations);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertDirectoryExists($dataDirectory);
    }

    public function testJsonModeIgnoresAnInvalidBackupDestination(): void
    {
        $this->useMissingDataDirectory('json');
        $this->replaceBackupDestinationsEnvironmentValue('ftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com/backups');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseModeRefusesBackupEmailRecipientsWithoutASender(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceMailerDsnEnvironmentValue('smtp://mail-user:' . self::MAILER_PASSWORD . '@smtp.example.com:587');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_BACKUP_EMAIL_SENDER: it is empty while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set.', $errorOutput);
        $this->assertStringContainsString(DocumentationSection::BackupByEmail->pointer(), $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModeRefusesAnInvalidBackupEmailRecipientByRankWithoutQuotingIt(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue("admin@example.com\nnot-an-address-value");
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('smtp://mail-user:' . self::MAILER_PASSWORD . '@smtp.example.com:587');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('GEOLOC_BACKUP_EMAIL_RECIPIENTS: recipient 2 is not a valid e-mail address.', $errorOutput);
        $this->assertStringNotContainsString('not-an-address-value', $errorOutput);
    }

    public function testDatabaseModeRefusesTheDefaultMailerDsnWhenBackupEmailRecipientsAreSet(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('null://null');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('MAILER_DSN: it sends no mail', $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModeRefusesAnInvalidMailerDsnWithoutPrintingThePassword(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('unknownscheme://mail-user:' . self::MAILER_PASSWORD . '@leaky-smtp.invalid:587');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertStringContainsString('MAILER_DSN: it is not a valid mailer DSN.', $errorOutput);
        $this->assertStringNotContainsString(self::MAILER_PASSWORD, $errorOutput);
        $this->assertStringNotContainsString('leaky-smtp', $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModeAcceptsBackupEmailRecipientsWithASenderAndASmtpMailerDsn(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com, backup@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('smtp://localhost:25');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertDirectoryExists($dataDirectory);
    }

    public function testDatabaseModeIgnoresTheMailerDsnAndTheSenderWithoutBackupEmailRecipients(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue(" \n ");
        $this->replaceBackupEmailSenderEnvironmentValue('not an address');
        $this->replaceMailerDsnEnvironmentValue('null://null');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
    }

    public function testJsonModeIgnoresTheBackupEmailVariables(): void
    {
        $this->useMissingDataDirectory('json');
        $this->replaceBackupEmailRecipientsEnvironmentValue('not an address');
        $this->replaceBackupEmailSenderEnvironmentValue('');
        $this->replaceMailerDsnEnvironmentValue('null://null');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    private function useEncryptionKey(?string $encryptionKey): void
    {
        if (null === $encryptionKey) {
            $this->removeEncryptionKeyEnvironmentValue();

            return;
        }

        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
    }

    private function useMissingDataDirectory(string $configurationStorageMode): string
    {
        $dataDirectory = $this->useTemporarySqliteDatabase($configurationStorageMode);
        rmdir($dataDirectory);

        return $dataDirectory;
    }

    private function runPrepareCommandExpectingAFailure(): string
    {
        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertSame('', $commandTester->getDisplay());

        $errorOutput = $commandTester->getErrorOutput();
        $this->assertMatchesRegularExpression('/\A[^\n]+\n\z/', $errorOutput, 'The error is expected on one single line.');

        return $errorOutput;
    }

    /**
     * Stores the hash through a kernel of its own, shut down before the command boots another one.
     */
    private function storeAdministratorPasswordHashInFreshBase(string $passwordHash): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeAdministratorPasswordHash($passwordHash);
        self::ensureKernelShutdown();
    }

    /**
     * Writes a mount table, in the format of /proc/self/mountinfo, that lists the given mount points, and returns its path.
     *
     * @param list<string> $mountPoints
     */
    private function writeMountInfoListing(array $mountPoints): string
    {
        $mountInfoLines = [];
        foreach ($mountPoints as $mountIndex => $mountPoint) {
            $mountInfoLines[] = sprintf('%d 1 8:1 /var/lib/docker/volumes/data/_data %s rw,relatime - ext4 /dev/sda1 rw', 100 + $mountIndex, $mountPoint);
        }

        $mountInfoFilePath = $this->getTemporarySqliteDirectory() . '-mountinfo';
        file_put_contents($mountInfoFilePath, implode("\n", $mountInfoLines) . "\n");
        $this->mountInfoFilePaths[] = $mountInfoFilePath;

        return $mountInfoFilePath;
    }

    /**
     * Without a mount table, the command reads the one of the process: the temporary data directory is not a mount point there.
     */
    private function runPrepareCommand(?string $mountInfoFilePath = null): CommandTester
    {
        $kernel = self::bootKernel();
        if (null !== $mountInfoFilePath) {
            static::getContainer()->set(DataDirectoryMountCheck::class, new DataDirectoryMountCheck($mountInfoFilePath, new Filesystem()));
        }
        $commandTester = new CommandTester((new Application($kernel))->find('app:configuration:prepare-source'));
        $commandTester->execute([], ['capture_stderr_separately' => true]);

        return $commandTester;
    }
}
