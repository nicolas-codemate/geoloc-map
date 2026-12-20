<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\DocumentationSection;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Tests\Unit\Security\AdministratorPasswordHashTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class PrepareConfigurationStorageModeCommandTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string BACKUP_DESTINATION_PASSWORD = 'Destination-Pa55word';

    private const string MAILER_PASSWORD = 'Mailer-Pa55word';

    protected function tearDown(): void
    {
        parent::tearDown();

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

        $this->assertErrorOutputContains('Environment variable "GEOLOC_DATA_DIR" must be a path, got an empty value.', $errorOutput);
    }

    public function testDatabaseModeReportsADataDirectoryThatCannotBeCreatedWithoutQuotingTheFilesystemError(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        mkdir($dataDirectory);
        $fileInPlaceOfAParentDirectory = $dataDirectory . '/not-a-directory';
        touch($fileInPlaceOfAParentDirectory);
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $fileInPlaceOfAParentDirectory . '/data');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('GEOLOC_DATA_DIR cannot be created', $errorOutput);
        $this->assertErrorOutputDoesNotContain('not-a-directory', $errorOutput);
    }

    public function testUnknownStorageModeFailsWithTheAcceptedValues(): void
    {
        $this->useMissingDataDirectory('sqlite');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('Invalid value "sqlite" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.', $errorOutput);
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

        $this->assertErrorOutputContains(sprintf('Invalid value "%s" for GEOLOC_CONFIG_STORAGE.', $storageModeHoldingAngleBrackets), $errorOutput);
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
    public function testDatabaseModeRefusesAMissingEncryptionKeyBeforeCreatingTheDataDirectory(?string $missingEncryptionKey): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->useEncryptionKey($missingEncryptionKey);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('GEOLOC_ENCRYPTION_KEY is empty.', $errorOutput);
        $this->assertErrorOutputContains('php bin/console app:encryption:generate-key', $errorOutput);
        $this->assertErrorOutputContains(DocumentationSection::EncryptionKey->pointer(), $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    #[DataProvider('malformedEncryptionKeyProvider')]
    public function testDatabaseModeRefusesAMalformedEncryptionKeyWithoutPrintingIt(string $malformedEncryptionKey): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->useEncryptionKey($malformedEncryptionKey);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('GEOLOC_ENCRYPTION_KEY is not a valid key:', $errorOutput);
        $this->assertErrorOutputContains('php bin/console app:encryption:generate-key', $errorOutput);
        $this->assertErrorOutputContains(DocumentationSection::EncryptionKey->pointer(), $errorOutput);
        $this->assertErrorOutputDoesNotContain(trim($malformedEncryptionKey), $errorOutput);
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

        $this->assertErrorOutputContains('ADMIN_PASSWORD_HASH is not a password hash:', $errorOutput);
        $this->assertErrorOutputContains('security:hash-password', $errorOutput);
        $this->assertErrorOutputContains('single quotes', $errorOutput);
        $this->assertErrorOutputContains('"$$"', $errorOutput);
        $this->assertErrorOutputContains(DocumentationSection::PasswordHashDollarSign->pointer(), $errorOutput);
        $this->assertErrorOutputDoesNotContain(trim($malformedHash), $errorOutput);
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

        $this->assertErrorOutputContains('GEOLOC_BACKUP_RETENTION_COUNT is "1": a whole number of 2 or more is expected (default 30).', $errorOutput);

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

        $this->assertErrorOutputContains('GEOLOC_BACKUP_DESTINATIONS entry 1: unknown scheme "ftp", accepted: sftp, s3.', $errorOutput);
        $this->assertErrorOutputDoesNotContain(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModePrintsTheBackupDestinationErrorAsTheDocumentedLine(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue('ftp://x@y/z');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertSame(
            'GEOLOC_BACKUP_DESTINATIONS entry 1: unknown scheme "ftp", accepted: sftp, s3. Expected formats: "sftp://user:password@host:22/path", "sftp://user@host/path?private_key=/absolute/path/to/key", "s3://access-key-id:secret@bucket/prefix?region=eu-west-3", or "s3://access-key-id:secret@bucket/prefix?endpoint=https://s3.example.com" for an S3-compatible storage. See docs/operations.md, section "Copies outside the server".' . "\n",
            $errorOutput,
        );
    }

    public function testDatabaseModeRefusesAMalformedBackupDestinationWithoutQuotingIt(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $malformedBackupDestination = 'sftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '/with-slash@backup.example.com/backups';
        $this->replaceBackupDestinationsEnvironmentValue($malformedBackupDestination);

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('GEOLOC_BACKUP_DESTINATIONS entry 1: it is not a valid URL.', $errorOutput);
        $this->assertErrorOutputDoesNotContain(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
        $this->assertErrorOutputDoesNotContain('backup-user', $errorOutput);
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

        $this->assertErrorOutputContains('GEOLOC_BACKUP_DESTINATIONS entry 1: it holds no "@", or more than one. An entry holds exactly one, between the credentials and the host. Separate two destinations with a space or a line break, not with a comma or a semicolon.', $errorOutput);
        $this->assertErrorOutputDoesNotContain(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
        $this->assertErrorOutputDoesNotContain('archive.example.com', $errorOutput);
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

        $this->assertErrorOutputContains('GEOLOC_BACKUP_DESTINATIONS entries 1 and 2 point to the same place (sftp://backup.example.com:22/backups).', $errorOutput);
        $this->assertErrorOutputDoesNotContain(self::BACKUP_DESTINATION_PASSWORD, $errorOutput);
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

        $this->assertErrorOutputContains('GEOLOC_BACKUP_EMAIL_SENDER: it is empty while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set.', $errorOutput);
        $this->assertErrorOutputContains(DocumentationSection::BackupByEmail->pointer(), $errorOutput);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseModeRefusesAnInvalidBackupEmailRecipientByRankWithoutQuotingIt(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue("admin@example.com\nnot-an-address-value");
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('smtp://mail-user:' . self::MAILER_PASSWORD . '@smtp.example.com:587');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('GEOLOC_BACKUP_EMAIL_RECIPIENTS: recipient 2 is not a valid e-mail address.', $errorOutput);
        $this->assertErrorOutputDoesNotContain('not-an-address-value', $errorOutput);
    }

    public function testDatabaseModeRefusesTheDefaultMailerDsnWhenBackupEmailRecipientsAreSet(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('null://null');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('MAILER_DSN: it sends no mail', $errorOutput);
    }

    public function testDatabaseModeRefusesAnInvalidMailerDsnWithoutPrintingThePassword(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('unknownscheme://mail-user:' . self::MAILER_PASSWORD . '@leaky-smtp.invalid:587');

        $errorOutput = $this->runPrepareCommandExpectingAFailure();

        $this->assertErrorOutputContains('MAILER_DSN: it is not a valid mailer DSN.', $errorOutput);
        $this->assertErrorOutputDoesNotContain(self::MAILER_PASSWORD, $errorOutput);
        $this->assertErrorOutputDoesNotContain('leaky-smtp', $errorOutput);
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

    private function assertErrorOutputContains(string $expectedText, string $errorOutput): void
    {
        $this->assertStringContainsString($expectedText, $errorOutput);
    }

    private function assertErrorOutputDoesNotContain(string $unexpectedText, string $errorOutput): void
    {
        $this->assertStringNotContainsString($unexpectedText, $errorOutput);
    }

    private function runPrepareCommand(): CommandTester
    {
        $kernel = self::bootKernel();
        $commandTester = new CommandTester((new Application($kernel))->find('app:configuration:prepare-source'));
        $commandTester->execute([], ['capture_stderr_separately' => true]);

        return $commandTester;
    }
}
