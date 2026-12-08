<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\DocumentationSection;
use App\Exception\InvalidAdministratorPasswordHashException;
use App\Exception\InvalidBackupDestinationException;
use App\Exception\InvalidBackupEmailConfigurationException;
use App\Exception\InvalidBackupRetentionCountException;
use App\Exception\InvalidConfigurationSourceException;
use App\Exception\InvalidEncryptionKeyException;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Tests\Unit\Security\AdministratorPasswordHashTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

class PrepareConfigurationSourceCommandTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string BACKUP_DESTINATION_PASSWORD = 'Destination-Pa55word';

    private const string MAILER_PASSWORD = 'Mailer-Pa55word';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testJsonSourcePrintsJsonAndDoesNotCreateTheDataDirectory(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('json');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseSourcePrintsDatabaseAndCreatesTheDataDirectory(): void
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
    public function testJsonSourceIgnoresAnEmptyDataDirectory(string $emptyDataDirectory): void
    {
        $this->useMissingDataDirectory('json');
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $emptyDataDirectory);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseSourceRefusesAnEmptyDataDirectory(): void
    {
        $this->useMissingDataDirectory('database');
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Environment variable "GEOLOC_DATA_DIR" must be a path, got an empty value.');

        $this->runPrepareCommand();
    }

    public function testUnknownSourceFailsWithTheAcceptedValues(): void
    {
        $this->useMissingDataDirectory('sqlite');

        $this->expectException(InvalidConfigurationSourceException::class);
        $this->expectExceptionMessage('Invalid value "sqlite" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.');

        $this->runPrepareCommand();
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
    public function testDatabaseSourceRefusesAMissingEncryptionKeyBeforeCreatingTheDataDirectory(?string $missingEncryptionKey): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->useEncryptionKey($missingEncryptionKey);

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidEncryptionKey();

        $this->assertStringStartsWith('GEOLOC_ENCRYPTION_KEY is empty.', $exceptionMessage);
        $this->assertStringContainsString('php bin/console app:encryption:generate-key', $exceptionMessage);
        $this->assertStringContainsString(DocumentationSection::EncryptionKey->pointer(), $exceptionMessage);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    #[DataProvider('malformedEncryptionKeyProvider')]
    public function testDatabaseSourceRefusesAMalformedEncryptionKeyWithoutPrintingIt(string $malformedEncryptionKey): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->useEncryptionKey($malformedEncryptionKey);

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidEncryptionKey();

        $this->assertStringStartsWith('GEOLOC_ENCRYPTION_KEY is not a valid key:', $exceptionMessage);
        $this->assertStringContainsString('php bin/console app:encryption:generate-key', $exceptionMessage);
        $this->assertStringContainsString(DocumentationSection::EncryptionKey->pointer(), $exceptionMessage);
        $this->assertStringNotContainsString(trim($malformedEncryptionKey), $exceptionMessage);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    #[DataProvider('missingEncryptionKeyProvider')]
    #[DataProvider('malformedEncryptionKeyProvider')]
    public function testJsonSourceIgnoresAnInvalidEncryptionKey(?string $invalidEncryptionKey): void
    {
        $this->useMissingDataDirectory('json');
        $this->useEncryptionKey($invalidEncryptionKey);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseSourceAcceptsARecognizedAdministratorPasswordHash(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
    }

    #[DataProviderExternal(AdministratorPasswordHashTest::class, 'blankHashProvider')]
    public function testDatabaseSourceAcceptsABlankAdministratorPasswordHash(string $blankHash): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceAdminPasswordHashEnvironmentValue($blankHash);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
    }

    #[DataProviderExternal(AdministratorPasswordHashTest::class, 'malformedHashProvider')]
    public function testDatabaseSourceRefusesAMalformedAdministratorPasswordHashWithoutPrintingIt(string $malformedHash): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceAdminPasswordHashEnvironmentValue($malformedHash);

        $exceptionMessage = $this->runPrepareCommandExpectingAMalformedAdministratorPasswordHash();

        $this->assertStringStartsWith('ADMIN_PASSWORD_HASH is not a password hash:', $exceptionMessage);
        $this->assertStringContainsString('security:hash-password', $exceptionMessage);
        $this->assertStringContainsString('single quotes', $exceptionMessage);
        $this->assertStringContainsString('"$$"', $exceptionMessage);
        $this->assertStringContainsString(DocumentationSection::PasswordHashDollarSign->pointer(), $exceptionMessage);
        $this->assertStringNotContainsString(trim($malformedHash), $exceptionMessage);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    #[DataProviderExternal(AdministratorPasswordHashTest::class, 'malformedHashProvider')]
    public function testJsonSourceIgnoresAMalformedAdministratorPasswordHash(string $malformedHash): void
    {
        $this->useMissingDataDirectory('json');
        $this->replaceAdminPasswordHashEnvironmentValue($malformedHash);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseSourceRefusesABackupRetentionCountBelowTwoBeforeCreatingTheDataDirectory(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupRetentionCountEnvironmentValue('1');

        try {
            $this->runPrepareCommand();
            $this->fail('The prepare command accepted a backup retention count of 1.');
        } catch (InvalidBackupRetentionCountException $invalidBackupRetentionCountException) {
            $this->assertStringStartsWith(
                'GEOLOC_BACKUP_RETENTION_COUNT is "1": a whole number of 2 or more is expected (default 30).',
                $invalidBackupRetentionCountException->getMessage(),
            );
        }

        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testJsonSourceIgnoresAnInvalidBackupRetentionCount(): void
    {
        $this->useMissingDataDirectory('json');
        $this->replaceBackupRetentionCountEnvironmentValue('abc');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseSourceRefusesAnUnknownBackupDestinationSchemeWithoutPrintingThePassword(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue('ftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com/backups');

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupDestination();

        $this->assertStringStartsWith('GEOLOC_BACKUP_DESTINATIONS entry 1: unknown scheme "ftp", accepted: sftp, s3.', $exceptionMessage);
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $exceptionMessage);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseSourceRefusesAMalformedBackupDestinationWithoutQuotingIt(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $malformedBackupDestination = 'sftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '/with-slash@backup.example.com/backups';
        $this->replaceBackupDestinationsEnvironmentValue($malformedBackupDestination);

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupDestination();

        $this->assertStringStartsWith('GEOLOC_BACKUP_DESTINATIONS entry 1: it is not a valid URL.', $exceptionMessage);
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $exceptionMessage);
        $this->assertStringNotContainsString('backup-user', $exceptionMessage);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseSourceRefusesTwoBackupDestinationsJoinedByACommaWithoutPrintingThePassword(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue(
            'sftp://backup-user:first-password@backup.example.com/backups'
            . ','
            . 'sftp://other-user:' . self::BACKUP_DESTINATION_PASSWORD . '@archive.example.com/backups',
        );

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupDestination();

        $this->assertStringStartsWith(
            'GEOLOC_BACKUP_DESTINATIONS entry 1: it holds no "@", or more than one. An entry holds exactly one, between the credentials and the host. Separate two destinations with a space or a line break, not with a comma or a semicolon.',
            $exceptionMessage,
        );
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $exceptionMessage);
        $this->assertStringNotContainsString('archive.example.com', $exceptionMessage);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseSourceRefusesTwoBackupDestinationsPointingToTheSamePlace(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue(
            'sftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com/backups'
            . "\n"
            . 'sftp://other-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com:22/backups/',
        );

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupDestination();

        $this->assertStringStartsWith(
            'GEOLOC_BACKUP_DESTINATIONS entries 1 and 2 point to the same place (sftp://backup.example.com:22/backups).',
            $exceptionMessage,
        );
        $this->assertStringNotContainsString(self::BACKUP_DESTINATION_PASSWORD, $exceptionMessage);
    }

    public function testDatabaseSourceAcceptsAPrivateKeyPathToAMissingFile(): void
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
    public function testDatabaseSourceAcceptsEmptyBackupDestinations(string $emptyBackupDestinations): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupDestinationsEnvironmentValue($emptyBackupDestinations);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertDirectoryExists($dataDirectory);
    }

    public function testJsonSourceIgnoresAnInvalidBackupDestination(): void
    {
        $this->useMissingDataDirectory('json');
        $this->replaceBackupDestinationsEnvironmentValue('ftp://backup-user:' . self::BACKUP_DESTINATION_PASSWORD . '@backup.example.com/backups');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseSourceRefusesBackupEmailRecipientsWithoutASender(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceMailerDsnEnvironmentValue('smtp://mail-user:' . self::MAILER_PASSWORD . '@smtp.example.com:587');

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupEmailConfiguration();

        $this->assertStringStartsWith('GEOLOC_BACKUP_EMAIL_SENDER: it is empty while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set.', $exceptionMessage);
        $this->assertStringContainsString(DocumentationSection::BackupByEmail->pointer(), $exceptionMessage);
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseSourceRefusesAnInvalidBackupEmailRecipientByRankWithoutQuotingIt(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue("admin@example.com\nnot-an-address-value");
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('smtp://mail-user:' . self::MAILER_PASSWORD . '@smtp.example.com:587');

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupEmailConfiguration();

        $this->assertStringStartsWith('GEOLOC_BACKUP_EMAIL_RECIPIENTS: recipient 2 is not a valid e-mail address.', $exceptionMessage);
        $this->assertStringNotContainsString('not-an-address-value', $exceptionMessage);
    }

    public function testDatabaseSourceRefusesTheDefaultMailerDsnWhenBackupEmailRecipientsAreSet(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('null://null');

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupEmailConfiguration();

        $this->assertStringStartsWith('MAILER_DSN: it sends no mail', $exceptionMessage);
    }

    public function testDatabaseSourceRefusesAnInvalidMailerDsnWithoutPrintingThePassword(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('admin@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.com');
        $this->replaceMailerDsnEnvironmentValue('unknownscheme://mail-user:' . self::MAILER_PASSWORD . '@leaky-smtp.invalid:587');

        $exceptionMessage = $this->runPrepareCommandExpectingAnInvalidBackupEmailConfiguration();

        $this->assertStringStartsWith('MAILER_DSN: it is not a valid mailer DSN.', $exceptionMessage);
        $this->assertStringNotContainsString(self::MAILER_PASSWORD, $exceptionMessage);
        $this->assertStringNotContainsString('leaky-smtp', $exceptionMessage);
    }

    public function testDatabaseSourceAcceptsBackupEmailRecipientsWithASenderAndASmtpMailerDsn(): void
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

    public function testDatabaseSourceIgnoresTheMailerDsnAndTheSenderWithoutBackupEmailRecipients(): void
    {
        $this->useMissingDataDirectory('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue(" \n ");
        $this->replaceBackupEmailSenderEnvironmentValue('not an address');
        $this->replaceMailerDsnEnvironmentValue('null://null');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
    }

    public function testJsonSourceIgnoresTheBackupEmailVariables(): void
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

    private function useMissingDataDirectory(string $configurationSource): string
    {
        $dataDirectory = $this->useTemporarySqliteDatabase($configurationSource);
        rmdir($dataDirectory);

        return $dataDirectory;
    }

    private function runPrepareCommandExpectingAnInvalidEncryptionKey(): string
    {
        try {
            $this->runPrepareCommand();
        } catch (InvalidEncryptionKeyException $invalidEncryptionKeyException) {
            return $invalidEncryptionKeyException->getMessage();
        }

        $this->fail('The prepare command accepted an invalid encryption key.');
    }

    private function runPrepareCommandExpectingAMalformedAdministratorPasswordHash(): string
    {
        try {
            $this->runPrepareCommand();
        } catch (InvalidAdministratorPasswordHashException $invalidAdministratorPasswordHashException) {
            return $invalidAdministratorPasswordHashException->getMessage();
        }

        $this->fail('The prepare command accepted a malformed administrator password hash.');
    }

    private function runPrepareCommandExpectingAnInvalidBackupDestination(): string
    {
        try {
            $this->runPrepareCommand();
        } catch (InvalidBackupDestinationException $invalidBackupDestinationException) {
            return $invalidBackupDestinationException->getMessage();
        }

        $this->fail('The prepare command accepted an invalid backup destination.');
    }

    private function runPrepareCommandExpectingAnInvalidBackupEmailConfiguration(): string
    {
        try {
            $this->runPrepareCommand();
        } catch (InvalidBackupEmailConfigurationException $invalidBackupEmailConfigurationException) {
            return $invalidBackupEmailConfigurationException->getMessage();
        }

        $this->fail('The prepare command accepted an invalid backup e-mail configuration.');
    }

    private function runPrepareCommand(): CommandTester
    {
        $kernel = self::bootKernel();
        $commandTester = new CommandTester((new Application($kernel))->find('app:configuration:prepare-source'));
        $commandTester->execute([]);

        return $commandTester;
    }
}
