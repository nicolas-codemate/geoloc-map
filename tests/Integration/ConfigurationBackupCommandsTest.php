<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\BackupDestinationFailure;
use App\Enum\ConfigurationBackupReason;
use App\Model\ConfigurationBackup;
use App\Model\PivotMessages;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizationLock;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Service\MapDefinitionConverter;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\PivotMapConfigurationCompleter;
use App\Tests\Support\ProgrammableMailerTransport;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ConfigurationBackupCommandsTest extends KernelTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use ClockSensitiveTrait;
    use DeliveryVanMapTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-backup-commands-9a4d62';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string SFTP_DESTINATION_PASSWORD = 'Sftp-Password-Commands-6b1f';

    private const string SFTP_DESTINATION_DSN = 'sftp://geoloc:' . self::SFTP_DESTINATION_PASSWORD . '@backup.example.com/srv/geoloc';

    private const string S3_DESTINATION_SECRET_ACCESS_KEY = 'S3-Secret-Commands-8c3e';

    private const string S3_DESTINATION_DSN = 's3://AKIACOMMANDSTEST:' . self::S3_DESTINATION_SECRET_ACCESS_KEY . '@geoloc-backups/production?region=eu-west-3';

    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';

    private const string S3_DESTINATION = 's3://s3.eu-west-3.amazonaws.com/geoloc-backups/production';

    private string $dataDirectory;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testCreateListAndRestoreRoundTrip(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $deliveryVanConfiguration = $this->getExporter()->exportAsJson();

        $createExecutionResult = self::runCommand('app:backup:create');

        $this->assertCommandIsSuccessful($createExecutionResult);
        $manualBackupId = $this->getNewestBackup()->id;
        $this->assertStringContainsString('-manual-1maps', $manualBackupId);
        $this->assertStringContainsString(sprintf('Backup %s created.', $manualBackupId), $this->flattenText($createExecutionResult->getDisplay()));

        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $listExecutionResult = self::runCommand('app:backup:list');

        $this->assertCommandIsSuccessful($listExecutionResult);
        $this->assertMatchesRegularExpression(
            sprintf('/%s\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\s+manual\s+1\s+\d+\s/', preg_quote($manualBackupId, '/')),
            $listExecutionResult->getDisplay(),
        );

        $restoreExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandIsSuccessful($restoreExecutionResult);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame($deliveryVanConfiguration, $this->getExporter()->exportAsJson());
        [$restoreBackup, $beforeRestoreBackup] = $this->getStore()->list();
        $this->assertSame(ConfigurationBackupReason::Restore, $restoreBackup->reason);
        $this->assertSame(ConfigurationBackupReason::BeforeRestore, $beforeRestoreBackup->reason);
        $restoreDisplay = $this->flattenText($restoreExecutionResult->getDisplay());
        $this->assertStringContainsString(sprintf('1 map(s) restored from backup %s: the stored configuration is replaced.', $manualBackupId), $restoreDisplay);
        $this->assertStringContainsString(sprintf('The previous configuration is saved as backup %s.', $beforeRestoreBackup->id), $restoreDisplay);

        foreach ([$createExecutionResult, $listExecutionResult, $restoreExecutionResult] as $executionResult) {
            $this->assertTextHoldsNoSecret($executionResult->getDisplay());
        }
    }

    public function testCreatePutsTheBackupOnTheDestinationOnceTheCommandHasFinished(): void
    {
        $this->useDatabaseModeWithOneDestination();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $exitCode = $this->runCommandThroughTheConsoleApplication('app:backup:create');

        $this->assertSame(0, $exitCode);
        $this->assertSame([$this->getNewestBackup()->id . '.json.enc'], $this->getAdapterFactory()->listStoredFileNames(self::SFTP_DESTINATION));
    }

    public function testCreateStillSucceedsWhenTheDestinationFails(): void
    {
        $this->useDatabaseModeWithOneDestination();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->getAdapterFactory()->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));

        $exitCode = $this->runCommandThroughTheConsoleApplication('app:backup:create');

        $this->assertSame(0, $exitCode);
        $this->assertCount(1, $this->getStore()->list());
        $this->assertSame([], $this->getAdapterFactory()->listStoredFileNames(self::SFTP_DESTINATION));
        $this->assertSame(BackupDestinationFailure::Unreachable, $this->getStatusStore()->findAll()[self::SFTP_DESTINATION]->lastFailure);
    }

    public function testSendToDestinationsSendsThePendingBackup(): void
    {
        $this->useDatabaseModeWithOneDestination();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $this->assertSame([], $this->getAdapterFactory()->listStoredFileNames(self::SFTP_DESTINATION));

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame([$this->getNewestBackup()->id . '.json.enc'], $this->getAdapterFactory()->listStoredFileNames(self::SFTP_DESTINATION));
        $display = $this->flattenText($executionResult->getDisplay());
        $this->assertStringContainsString(self::SFTP_DESTINATION . ': 1 sent, 0 deleted', $display);
        $this->assertStringContainsString('Every destination holds the backups.', $display);
        $this->assertNotNull($this->getStatusStore()->findAll()[self::SFTP_DESTINATION]->lastSucceededAt);
    }

    public function testSendToDestinationsWithoutAnyDestinationPrintsANote(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(
            'GEOLOC_BACKUP_DESTINATIONS and GEOLOC_BACKUP_EMAIL_RECIPIENTS are empty: there is no destination to send the backups to.',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertFileDoesNotExist($this->dataDirectory . '/backup-destination-status.json');
    }

    public function testSendToDestinationsWithOnlyEmailRecipientsSendsTheNewestBackupByEmail(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceBackupEmailRecipientsEnvironmentValue('ops@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.fr');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $mailerTransport = self::getContainer()->get(ProgrammableMailerTransport::class);
        $this->assertInstanceOf(ProgrammableMailerTransport::class, $mailerTransport);
        $this->assertSame([], $mailerTransport->listSentEmails());

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandIsSuccessful($executionResult);
        $display = $this->flattenText($executionResult->getDisplay());
        $this->assertStringContainsString('email://ops@example.com: 1 sent, 0 deleted', $display);
        $this->assertStringContainsString('Every destination holds the backups.', $display);
        $this->assertCount(1, $mailerTransport->listSentEmails());
    }

    public function testSendToDestinationsFailsWhenOneDestinationFailsAndStillSendsToTheOther(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN . ' ' . self::S3_DESTINATION_DSN);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $this->getAdapterFactory()->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandFailed($executionResult);
        $this->assertSame([], $this->getAdapterFactory()->listStoredFileNames(self::SFTP_DESTINATION));
        $this->assertSame([$this->getNewestBackup()->id . '.json.enc'], $this->getAdapterFactory()->listStoredFileNames(self::S3_DESTINATION));
        $display = $this->flattenText($executionResult->getErrorOutput());
        $this->assertStringContainsString(self::SFTP_DESTINATION . ': failed (unreachable)', $display);
        $this->assertStringContainsString(self::S3_DESTINATION . ': 1 sent, 0 deleted', $executionResult->getOutput());
        $this->assertStringNotContainsString(self::SFTP_DESTINATION, $executionResult->getOutput());
        $this->assertStringContainsString('1 destination(s) did not receive every backup: the errors are logged.', $display);
        $this->assertDisplayHoldsNoDestinationSecret($executionResult->getDisplay());
    }

    public function testSendToDestinationsFailsWhenABackupRecordedDuringTheSendIsMissing(): void
    {
        $this->useDatabaseModeWithOneDestination();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $backupStore = self::getContainer()->get(ConfigurationBackupStore::class);
        $this->getAdapterFactory()->runBeforeEachWrite(self::SFTP_DESTINATION, static function () use ($backupStore): void {
            $plainConfigurationJson = json_encode([['mapName' => 'delivery_van_' . bin2hex(random_bytes(4))]], JSON_THROW_ON_ERROR);
            $backupStore->runExclusively(static fn (): ConfigurationBackup => $backupStore->write($plainConfigurationJson, ConfigurationBackupReason::Manual, 1));
        });

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandFailed($executionResult);
        $display = $this->flattenText($executionResult->getErrorOutput());
        $this->assertStringContainsString(self::SFTP_DESTINATION . ': 3 sent, 0 deleted, a backup recorded during the send is missing, the next run sends it', $display);
        $this->assertStringContainsString('1 destination(s) did not receive every backup: the errors are logged.', $display);
    }

    public function testSendToDestinationsRefusesAnInvalidConfigurationWithoutPrintingItsSecrets(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN . '?unknown_option=' . self::SFTP_DESTINATION_PASSWORD);
        $this->createDatabaseSchema(self::bootKernel());

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('GEOLOC_BACKUP_DESTINATIONS entry 1:', $this->flattenText($executionResult->getErrorOutput()));
        $this->assertDisplayHoldsNoDestinationSecret($executionResult->getDisplay());
        $this->assertFileDoesNotExist($this->dataDirectory . '/backup-destination-status.json');
    }

    public function testSendToDestinationsFailsWhenTheSynchronizationCannotRun(): void
    {
        $this->useDatabaseModeWithOneDestination();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        file_put_contents($this->dataDirectory . '/backups', 'not a directory');

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('The backups were not sent: the error is logged.', $this->flattenText($executionResult->getErrorOutput()));
    }

    #[Group('slow')]
    public function testSendToDestinationsFailsAfterTheMaximumWaitWhileAnotherSendRuns(): void
    {
        $this->useDatabaseModeWithOneDestination();
        static::mockTime('2026-12-07 10:00:00');
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->dataDirectory . '/backups', BackupDestinationSynchronizationLock::LOCK_NAME);

        try {
            $executionResult = self::runCommand('app:backup:send-to-destinations');
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            'Another send to the destinations is running: the backups were not sent. Run the command again once it has ended.',
            $this->flattenText($executionResult->getErrorOutput()),
        );
        $this->assertSame([], $this->getAdapterFactory()->listStoredFileNames(self::SFTP_DESTINATION));
        $this->assertSame('2026-12-07 10:01:00', Clock::get()->now()->format('Y-m-d H:i:s'));
    }

    public function testJsonModeRefusesSendToDestinationsWithoutReadingTheDestinations(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($this->dataDirectory);
        $this->replaceBackupDestinationsEnvironmentValue('not-a-destination');
        self::bootKernel();

        $executionResult = self::runCommand('app:backup:send-to-destinations');

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            'json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup to send.',
            $this->flattenText($executionResult->getErrorOutput()),
        );
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    public function testCreatingTwiceWritesOneBackupAndPrintsANote(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $firstBackupId = $this->getNewestBackup()->id;

        $executionResult = self::runCommand('app:backup:create');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertCount(1, $this->getStore()->list());
        $this->assertStringContainsString(
            sprintf('The configuration is identical to backup %s: no file written.', $firstBackupId),
            $this->flattenText($executionResult->getDisplay()),
        );
    }

    public function testCreateIsIdenticalToTheBackupRecordedByASaveWhoseCoordinatesTheBaseRounds(): void
    {
        $this->useDatabaseMode();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $mapDefinitionConverter = static::getContainer()->get(MapDefinitionConverter::class);
        $this->assertInstanceOf(MapDefinitionConverter::class, $mapDefinitionConverter);
        $recorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
        $this->assertInstanceOf(ConfigurationBackupRecorder::class, $recorder);
        $entityManager->persist($mapDefinitionConverter->toMapDefinition(
            PivotMapConfigurationCompleter::completeMapForStorage(['mapName' => 'delivery_van', 'default_latitude' => 48.85751234567891, 'default_longitude' => -0.0]),
            new DateTimeImmutable('2026-12-06 10:00:00'),
        ));
        $entityManager->flush();
        $recorder->record(ConfigurationBackupReason::Modification);
        $this->assertCount(1, $this->getStore()->list());
        self::ensureKernelShutdown();
        self::bootKernel();

        $executionResult = self::runCommand('app:backup:create');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertCount(1, $this->getStore()->list());
        $newestBackup = $this->getNewestBackup();
        $this->assertStringContainsString(
            sprintf('The configuration is identical to backup %s: no file written.', $newestBackup->id),
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertSame($this->getExporter()->exportAsJson(), $this->getStore()->readDecryptedContents($newestBackup->id));
    }

    public function testRecordKeepsTheSavedEntitiesManagedAndTheBackupEqualToAFreshExport(): void
    {
        $this->useDatabaseMode();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $mapDefinitionConverter = static::getContainer()->get(MapDefinitionConverter::class);
        $this->assertInstanceOf(MapDefinitionConverter::class, $mapDefinitionConverter);
        $recorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
        $this->assertInstanceOf(ConfigurationBackupRecorder::class, $recorder);
        $mapDefinition = $mapDefinitionConverter->toMapDefinition(
            PivotMapConfigurationCompleter::completeMapForStorage([
                'mapName' => 'delivery_van',
                'default_latitude' => 48.85751234567891,
                'default_longitude' => -0.0,
                'objects' => [[
                    'name' => 'Van',
                    'url' => 'https://api.example.com/van',
                    'query_params' => ['api_key' => self::SECRET_API_KEY],
                    'latitude_json_path' => 'lat',
                    'longitude_json_path' => 'lng',
                ]],
                'time_ranges' => [['days' => ['Saturday'], 'startTime' => '09:00', 'endTime' => '12:00']],
            ]),
            new DateTimeImmutable('2026-12-06 10:00:00'),
        );
        $entityManager->persist($mapDefinition);
        $entityManager->flush();

        $recorder->record(ConfigurationBackupReason::Modification);

        $this->assertTrue($entityManager->contains($mapDefinition));
        $this->assertTrue($entityManager->contains($mapDefinition->getGeolocatedObjects()->first()));
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->assertSame($this->getExporter()->exportAsJson(), $this->getStore()->readDecryptedContents($this->getNewestBackup()->id));
    }

    public function testCreateWithoutAnyMapWritesNothing(): void
    {
        $this->useDatabaseMode();

        $executionResult = self::runCommand('app:backup:create');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame([], $this->getStore()->list());
        $this->assertStringContainsString('The configuration holds no map: no file written.', $this->flattenText($executionResult->getDisplay()));
    }

    public function testCreateIsRefusedWhenAnObjectCannotBeDecrypted(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');

        $executionResult = self::runCommand('app:backup:create');

        $this->assertCommandFailed($executionResult);
        $this->assertSame([], $this->getStore()->list());
        $this->assertStringContainsString(' * carte « delivery_van », objet « Van »', $executionResult->getErrorOutput());
        $this->assertStringContainsString('No backup written: 1 object(s) cannot be decrypted. Check GEOLOC_ENCRYPTION_KEY.', $this->flattenText($executionResult->getErrorOutput()));
    }

    public function testListWithoutAnyBackupPrintsANote(): void
    {
        $this->useDatabaseMode();

        $executionResult = self::runCommand('app:backup:list');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString('No backup yet.', $this->flattenText($executionResult->getDisplay()));
    }

    public function testRestoreOverAnUndecryptableObjectNeedsTheWithoutPriorBackupOption(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $manualBackupId = $this->getNewestBackup()->id;
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $this->alterStoredQueryParameters('Van');
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $refusedExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandFailed($refusedExecutionResult);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertStringContainsString(' * carte « delivery_van », objet « Van »', $refusedExecutionResult->getErrorOutput());
        $this->assertStringContainsString(
            'Restore refused: 1 object(s) of the current configuration cannot be decrypted, so it cannot be backed up first. Check GEOLOC_ENCRYPTION_KEY, or run again with --without-prior-backup to lose them.',
            $this->flattenText($refusedExecutionResult->getErrorOutput()),
        );

        $allowedExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId, '--without-prior-backup' => true]);

        $this->assertCommandIsSuccessful($allowedExecutionResult);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStringContainsString(self::SECRET_API_KEY, $this->getExporter()->exportAsJson());
        $this->assertStringContainsString(
            'The previous configuration was not backed up (--without-prior-backup): 1 object(s) that could not be decrypted are lost.',
            $this->flattenText($allowedExecutionResult->getDisplay()),
        );
        $this->assertTextHoldsNoSecret($refusedExecutionResult->getDisplay() . $allowedExecutionResult->getDisplay());
    }

    public function testRestoreWhoseOwnBackupCannotBeWrittenKeepsTheMapsAndWarns(): void
    {
        $this->useDatabaseMode();
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        self::runCommand('app:backup:create');
        $manualBackupId = $this->getNewestBackup()->id;
        $this->storeMapConfigurations([['mapName' => 'depot']]);
        $this->makeTheBackupsDirectoryUnusableOnceTheConfigurationIsReplaced();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(['bike_fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStringContainsString(
            'The configuration is restored, but its backup failed: the error is logged.',
            $this->flattenText($executionResult->getDisplay()),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forgedBackupIdProvider(): iterable
    {
        yield 'parent directory' => ['../x'];
        yield 'absolute path' => ['/etc/passwd'];
        yield 'valid id followed by a path' => ['20261207T090000.000000Z-manual-1maps/../../geoloc-map'];
        yield 'unknown reason' => ['20261207T090000.000000Z-unknown-1maps'];
        yield 'trailing line feed' => ["20261207T090000.000000Z-manual-1maps\n"];
    }

    #[DataProvider('forgedBackupIdProvider')]
    public function testForgedBackupIdIsRefused(string $forgedBackupId): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $forgedBackupId]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('does not exist. Nothing was restored.', $this->flattenText($executionResult->getErrorOutput()));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([], $this->getStore()->list());
    }

    public function testUnknownBackupIdHoldingAConsoleTagIsPrintedAsGiven(): void
    {
        $this->useDatabaseMode();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => '<fg=red>backup']);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('Configuration backup "<fg=red>backup" does not exist. Nothing was restored.', $this->flattenText($executionResult->getErrorOutput()));
    }

    public function testAlteredBackupIsRefusedAndChangesNothing(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $manualBackupId = $this->getNewestBackup()->id;
        $backupFilePath = $this->dataDirectory . '/backups/' . $manualBackupId . '.json.enc';
        $encryptedContents = (string) file_get_contents($backupFilePath);
        $encryptedContents[-1] = chr(ord($encryptedContents[-1]) ^ 0x01);
        file_put_contents($backupFilePath, $encryptedContents);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            sprintf('Configuration backup "%s" cannot be decrypted: it is altered, truncated, or encrypted with another key than GEOLOC_ENCRYPTION_KEY. Nothing was restored.', $manualBackupId),
            $this->flattenText($executionResult->getErrorOutput()),
        );
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertCount(1, $this->getStore()->list());
    }

    public function testBackupEncryptedWithAnotherKeyIsRefusedAndChangesNothing(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::runCommand('app:backup:create');
        $manualBackupId = $this->getNewestBackup()->id;
        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            sprintf('Configuration backup "%s" cannot be decrypted: it is altered, truncated, or encrypted with another key than GEOLOC_ENCRYPTION_KEY. Nothing was restored.', $manualBackupId),
            $this->flattenText($executionResult->getErrorOutput()),
        );
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertStringNotContainsString(self::ANOTHER_VALID_ENCRYPTION_KEY, $executionResult->getDisplay());
    }

    public function testBackupRefusedByTheValidationIsListedWithItsErrors(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $store = $this->getStore();
        $invalidBackup = $store->runExclusively(
            static fn (): ConfigurationBackup => $store->write('[{"mapName": "first_map"}, {"mapName": "<b>second_map</b>", "default_zoom_level": "far"}]', ConfigurationBackupReason::Manual, 2),
        );
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $invalidBackup->id]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(' * 2e carte du fichier, default_zoom_level', $executionResult->getErrorOutput());
        $this->assertStringContainsString(sprintf('Backup %s is refused: nothing was restored.', $invalidBackup->id), $this->flattenText($executionResult->getErrorOutput()));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertCount(1, $this->getStore()->list());
    }

    public function testBackupHoldingTheValuesTheJsonModeKeepsIsRestoredAndItsWarningsAreListed(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $store = $this->getStore();
        $backupHoldingKeptValues = $store->runExclusively(
            static fn (): ConfigurationBackup => $store->write('[{"mapName": "my car", "refresh_interval": 1500}]', ConfigurationBackupReason::Initial, 1),
        );

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $backupHoldingKeptValues->id]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(['my car'], $this->fetchStoredMapNamesOrderedBy('id'));
        $display = $this->flattenText($executionResult->getDisplay());
        $this->assertStringContainsString(PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE, $display);
        $this->assertStringContainsString(sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'my car'), $display);
        $this->assertStringContainsString(sprintf('1 map(s) restored from backup %s: the stored configuration is replaced.', $backupHoldingKeptValues->id), $display);
    }

    public function testJsonModeRefusesTheThreeCommandsWithoutCreatingTheDataDirectory(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($this->dataDirectory);
        self::bootKernel();

        $createExecutionResult = self::runCommand('app:backup:create');
        $listExecutionResult = self::runCommand('app:backup:list');
        $restoreExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => '20261207T090000.000000Z-manual-1maps']);

        $this->assertCommandFailed($createExecutionResult);
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to back up.', $this->flattenText($createExecutionResult->getErrorOutput()));
        $this->assertCommandFailed($listExecutionResult);
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup.', $this->flattenText($listExecutionResult->getErrorOutput()));
        $this->assertCommandFailed($restoreExecutionResult);
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to restore into.', $this->flattenText($restoreExecutionResult->getErrorOutput()));
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    private function useDatabaseMode(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
    }

    private function useDatabaseModeWithOneDestination(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN);
        $this->createDatabaseSchema(self::bootKernel());
    }

    /**
     * Unlike runCommand(), the console application dispatches console.terminate, where the backups are sent.
     */
    private function runCommandThroughTheConsoleApplication(string $commandName): int
    {
        $this->assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        return $application->run(new ArrayInput(['command' => $commandName]), new BufferedOutput());
    }

    private function getAdapterFactory(): InMemoryBackupDestinationFilesystemAdapterFactory
    {
        $adapterFactory = static::getContainer()->get(BackupDestinationFilesystemAdapterFactoryInterface::class);
        $this->assertInstanceOf(InMemoryBackupDestinationFilesystemAdapterFactory::class, $adapterFactory);

        return $adapterFactory;
    }

    private function getStatusStore(): BackupDestinationStatusStore
    {
        $statusStore = static::getContainer()->get(BackupDestinationStatusStore::class);
        $this->assertInstanceOf(BackupDestinationStatusStore::class, $statusStore);

        return $statusStore;
    }

    private function makeTheBackupsDirectoryUnusableOnceTheConfigurationIsReplaced(): void
    {
        $backupsDirectory = $this->dataDirectory . '/backups';
        static::getContainer()->get(EntityManagerInterface::class)->getEventManager()->addEventListener(
            Events::postFlush,
            new class($backupsDirectory) {
                public function __construct(private readonly string $backupsDirectory)
                {
                }

                public function postFlush(): void
                {
                    if (is_dir($this->backupsDirectory)) {
                        rename($this->backupsDirectory, $this->backupsDirectory . '-moved');
                        touch($this->backupsDirectory);
                    }
                }
            },
        );
    }

    private function getNewestBackup(): ConfigurationBackup
    {
        $newestBackup = $this->getStore()->list()[0] ?? null;
        $this->assertNotNull($newestBackup);

        return $newestBackup;
    }

    private function getStore(): ConfigurationBackupStore
    {
        $store = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $store);

        return $store;
    }

    private function getExporter(): MapConfigurationExporter
    {
        $exporter = static::getContainer()->get(MapConfigurationExporter::class);
        $this->assertInstanceOf(MapConfigurationExporter::class, $exporter);

        return $exporter;
    }

    /**
     * The blocks of the console style wrap long lines, which would split a sentence, and start each line of a note with "!".
     */
    private function flattenText(string $text): string
    {
        $textWithoutNoteLineStarts = (string) preg_replace('/^ ! /m', '', $text);

        return (string) preg_replace('/\s+/', ' ', $textWithoutNoteLineStarts);
    }

    private function assertTextHoldsNoSecret(string $text): void
    {
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) preg_replace('/\s+/', '', $text));
    }

    private function assertDisplayHoldsNoDestinationSecret(string $display): void
    {
        $displayWithoutWhitespace = (string) preg_replace('/\s+/', '', $display);
        $this->assertStringNotContainsString(self::SFTP_DESTINATION_PASSWORD, $displayWithoutWhitespace);
        $this->assertStringNotContainsString(self::S3_DESTINATION_SECRET_ACCESS_KEY, $displayWithoutWhitespace);
    }
}
