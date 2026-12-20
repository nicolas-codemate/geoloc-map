<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\ScheduledConfigurationBackupRun;
use App\Scheduler\ConfigurationBackupScheduleProvider;
use App\Scheduler\Handler\RunScheduledConfigurationBackupHandler;
use App\Scheduler\Message\RunScheduledConfigurationBackup;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationSynchronizationRequest;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupStore;
use App\Service\GeolocEncryptionKeyChecker;
use App\Service\ScheduledConfigurationBackupRunStore;
use App\Tests\Support\BufferedLogMessagesTrait;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\ProgrammableMailerTransport;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use Psr\Container\ContainerInterface;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

class RunScheduledConfigurationBackupHandlerTest extends KernelTestCase
{
    use BufferedLogMessagesTrait;
    use ClockSensitiveTrait;
    use DeliveryVanMapTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-scheduled-backup-5e8a17';

    private const string SCHEDULER_TRANSPORT_NAME = 'scheduler_configuration_backup';

    private const string SFTP_DESTINATION_DSN = 'sftp://geoloc:Sftp-Password-Scheduled-3c8e@backup.example.com/srv/geoloc';

    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';

    private string $dataDirectory;

    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->logger = new BufferingLogger();
        $this->createDatabaseSchema(self::bootKernel());
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testFirstRunWritesAScheduledBackupAndStoresItsDateAndResult(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 03:00:00');

        $this->createHandler($clock)(new RunScheduledConfigurationBackup());

        $scheduledBackupFilePaths = $this->listScheduledBackupFilePaths();
        $this->assertCount(1, $scheduledBackupFilePaths);
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) file_get_contents($scheduledBackupFilePaths[0]));
        $this->assertStoredRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00');
        $this->assertContains(
            sprintf('Scheduled configuration backup ran: created, backup "%s"', basename($scheduledBackupFilePaths[0], '.json.enc')),
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testUnchangedConfigurationWritesNoFileAndStoresTheNewRunDate(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 03:00:00');
        $handler = $this->createHandler($clock);
        $handler(new RunScheduledConfigurationBackup());
        $firstScheduledBackupFilePaths = $this->listScheduledBackupFilePaths();

        $clock->modify('2026-12-08 03:00:00');
        $handler(new RunScheduledConfigurationBackup());

        $this->assertSame($firstScheduledBackupFilePaths, $this->listScheduledBackupFilePaths());
        $this->assertStoredRun('2026-12-08 03:00:00', ConfigurationBackupRecordingStatus::IdenticalToNewest, '2026-12-09 03:00:00');
    }

    public function testRunAfterAMissingBackupWritesItAgain(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 03:00:00');
        $handler = $this->createHandler($clock);
        $handler(new RunScheduledConfigurationBackup());
        (new Filesystem())->remove($this->listScheduledBackupFilePaths());

        $clock->modify('2026-12-08 03:00:00');
        $handler(new RunScheduledConfigurationBackup());

        $this->assertCount(1, $this->listScheduledBackupFilePaths());
        $this->assertStoredRun('2026-12-08 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-09 03:00:00');
    }

    public function testFailedBackupIsStoredAsFailedWithoutThrowing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        (new Filesystem())->dumpFile($this->dataDirectory . '/backups', 'not a directory');
        $clock = $this->mockParisTime('2026-12-07 03:00:00');

        $this->createHandler($clock)(new RunScheduledConfigurationBackup());

        $this->assertStoredRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Failed, '2026-12-08 03:00:00');
        $this->assertContains('Scheduled configuration backup ran: failed', $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testRunThatCannotBeStoredIsLoggedWithoutThrowing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        mkdir($this->dataDirectory . '/scheduled-backup-run.json');
        $clock = $this->mockParisTime('2026-12-07 03:00:00');

        $this->createHandler($clock)(new RunScheduledConfigurationBackup());

        $this->assertCount(1, $this->listScheduledBackupFilePaths());
        $this->assertNull($this->getRunStore()->findLast());
        $this->assertSame(
            ['Scheduled configuration backup: the result could not be stored: Symfony\Component\Filesystem\Exception\IOException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testObjectEditedByAnotherConnectionBetweenTwoRunsIsBackedUpWithItsNewValue(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 03:00:00');
        $handler = $this->createHandler($clock);
        $handler(new RunScheduledConfigurationBackup());

        $concurrentConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->dataDirectory . '/geoloc-map.sqlite']);
        $concurrentConnection->executeStatement("UPDATE geolocated_object_definition SET latitude_json_path = 'position.latitude' WHERE name = 'Van'");
        $concurrentConnection->executeStatement("UPDATE map_definition SET custom_message = 'Van au garage' WHERE name = 'delivery_van'");
        $concurrentConnection->close();
        $clock->modify('2026-12-08 03:00:00');
        $handler(new RunScheduledConfigurationBackup());

        $this->assertStoredRun('2026-12-08 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-09 03:00:00');
        $scheduledBackupFilePaths = $this->listScheduledBackupFilePaths();
        $this->assertCount(2, $scheduledBackupFilePaths);
        $newestBackupContents = $this->getBackupStore()->readDecryptedContents(basename($scheduledBackupFilePaths[1], '.json.enc'));
        $this->assertStringContainsString('"latitude_json_path": "position.latitude"', $newestBackupContents);
        $this->assertStringContainsString('"custom_message": "Van au garage"', $newestBackupContents);
    }

    public function testDestinationFailingAtAFirstRunReceivesTheBackupAtTheSecondRunEvenWhenTheConfigurationIsIdentical(): void
    {
        self::ensureKernelShutdown();
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN);
        self::bootKernel();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 03:00:00');
        $adapterFactory = $this->getAdapterFactory();
        $adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));
        $handler = $this->createHandler($clock);
        $handler(new RunScheduledConfigurationBackup());
        $this->assertSame([], $adapterFactory->listStoredFileNames(self::SFTP_DESTINATION));

        $adapterFactory->stopFailing(self::SFTP_DESTINATION);
        $clock->modify('2026-12-08 03:00:00');
        $handler(new RunScheduledConfigurationBackup());

        $this->assertStoredRun('2026-12-08 03:00:00', ConfigurationBackupRecordingStatus::IdenticalToNewest, '2026-12-09 03:00:00');
        $this->assertSame(
            array_map(basename(...), $this->listScheduledBackupFilePaths()),
            $adapterFactory->listStoredFileNames(self::SFTP_DESTINATION),
        );
    }

    public function testTwoScheduledRunsWithAnUnchangedConfigurationSendOneEmailInTotal(): void
    {
        self::ensureKernelShutdown();
        $this->replaceBackupEmailRecipientsEnvironmentValue('ops@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.fr');
        self::bootKernel();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 03:00:00');
        $handler = $this->createHandler($clock);

        $handler(new RunScheduledConfigurationBackup());
        $clock->modify('2026-12-08 03:00:00');
        $handler(new RunScheduledConfigurationBackup());

        $mailerTransport = static::getContainer()->get(ProgrammableMailerTransport::class);
        $this->assertInstanceOf(ProgrammableMailerTransport::class, $mailerTransport);
        $this->assertCount(1, $mailerTransport->listSentEmails());
        $this->assertStoredRun('2026-12-08 03:00:00', ConfigurationBackupRecordingStatus::IdenticalToNewest, '2026-12-09 03:00:00');
    }

    public function testTheRunTakesTheSendRequestOfItsRecordingSoNoSecondSendStartsWhenTheWorkerStops(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 03:00:00');

        $this->createHandler($clock)(new RunScheduledConfigurationBackup());

        $this->assertCount(1, $this->listScheduledBackupFilePaths());
        $this->assertFalse($this->getSynchronizationRequest()->takeRequest());
    }

    public function testMessageDispatchedOnTheBusRunsTheHandler(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->mockParisTime('2026-12-07 03:00:00');

        $this->getMessageBus()->dispatch(new RunScheduledConfigurationBackup());

        $this->assertCount(1, $this->listScheduledBackupFilePaths());
        $this->assertStoredRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00');
    }

    public function testSchedulerTransportYieldsTheMessageOnceTheCronDateIsPassed(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $clock = $this->mockParisTime('2026-12-07 02:59:59');
        $schedulerReceiver = $this->getSchedulerReceiver();

        $this->assertSame([], iterator_to_array($schedulerReceiver->get(), false));

        $clock->sleep(2);
        $receivedEnvelopes = iterator_to_array($schedulerReceiver->get(), false);

        $this->assertCount(1, $receivedEnvelopes);
        $this->assertInstanceOf(RunScheduledConfigurationBackup::class, $receivedEnvelopes[0]->getMessage());
        $scheduledStamp = $receivedEnvelopes[0]->last(ScheduledStamp::class);
        $this->assertInstanceOf(ScheduledStamp::class, $scheduledStamp);
        $this->assertEquals(new DateTimeImmutable('2026-12-07 03:00:00'), $scheduledStamp->messageContext->triggeredAt);
        $this->assertSame([], iterator_to_array($schedulerReceiver->get(), false));

        $this->getMessageBus()->dispatch($receivedEnvelopes[0]->with(new ReceivedStamp(self::SCHEDULER_TRANSPORT_NAME)));

        $this->assertCount(1, $this->listScheduledBackupFilePaths());
        $this->assertStoredRun('2026-12-07 03:00:01', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00');
    }

    public function testRunWithoutKeyIsSkippedWithoutBackupNorStoredRun(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();
        $clock = $this->mockParisTime('2026-12-07 03:00:00');

        $this->createHandler($clock)(new RunScheduledConfigurationBackup());

        $this->assertSame([], $this->listScheduledBackupFilePaths());
        $this->assertNull($this->getRunStore()->findLast());
        $this->assertSame(
            [sprintf('Scheduled configuration backup skipped: %s', InvalidEncryptionKeyException::missingFromVariableAndFile($this->getEncryptionKeyFilePath())->getMessage())],
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testKeyFileWrittenAfterASkippedRunIsUsedByTheNextRunOfTheSameWorker(): void
    {
        $testSuiteEncryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'] ?? null;
        $this->assertIsString($testSuiteEncryptionKey);
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();
        $clock = $this->mockParisTime('2026-12-07 03:00:00');

        $this->getMessageBus()->dispatch(new RunScheduledConfigurationBackup());
        $this->assertSame([], $this->listScheduledBackupFilePaths());

        $this->writeEncryptionKeyFile($testSuiteEncryptionKey . "\n");
        $clock->modify('2026-12-08 03:00:00');
        $this->getMessageBus()->dispatch(new RunScheduledConfigurationBackup());

        $this->assertCount(1, $this->listScheduledBackupFilePaths());
        $this->assertStoredRun('2026-12-08 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-09 03:00:00');
    }

    private function mockParisTime(string $parisDateTime): MockClock
    {
        $clock = static::mockTime(new DateTimeImmutable($parisDateTime));
        $this->assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    private function createHandler(MockClock $clock): RunScheduledConfigurationBackupHandler
    {
        $container = static::getContainer();

        return new RunScheduledConfigurationBackupHandler(
            static fn (): ConfigurationBackupRecorder => $container->get(ConfigurationBackupRecorder::class),
            $this->getRunStore(),
            $container->get(ConfigurationBackupScheduleProvider::class),
            $this->getSynchronizationRequest(),
            static fn (): BackupDestinationSynchronizer => $container->get(BackupDestinationSynchronizer::class),
            static fn (): GeolocEncryptionKeyChecker => $container->get(GeolocEncryptionKeyChecker::class),
            $container->get(EntityManagerInterface::class),
            $clock,
            $this->logger,
        );
    }

    private function assertStoredRun(string $expectedParisRanAt, ConfigurationBackupRecordingStatus $expectedStatus, string $expectedParisNextRunAt): void
    {
        $storedRun = $this->getRunStore()->findLast();

        $this->assertInstanceOf(ScheduledConfigurationBackupRun::class, $storedRun);
        $this->assertEquals(new DateTimeImmutable($expectedParisRanAt), $storedRun->ranAt);
        $this->assertSame($expectedStatus, $storedRun->status);
        $this->assertEquals(new DateTimeImmutable($expectedParisNextRunAt), $storedRun->nextRunAt);
        $this->assertSame('0 3 * * *', $storedRun->scheduleExpression);
    }

    /**
     * @return list<string> oldest first
     */
    private function listScheduledBackupFilePaths(): array
    {
        $scheduledBackupFilePaths = glob($this->dataDirectory . '/backups/*-scheduled-*maps.json.enc');
        $this->assertIsArray($scheduledBackupFilePaths);

        return $scheduledBackupFilePaths;
    }

    private function getRunStore(): ScheduledConfigurationBackupRunStore
    {
        $runStore = static::getContainer()->get(ScheduledConfigurationBackupRunStore::class);
        $this->assertInstanceOf(ScheduledConfigurationBackupRunStore::class, $runStore);

        return $runStore;
    }

    private function getSynchronizationRequest(): BackupDestinationSynchronizationRequest
    {
        $synchronizationRequest = static::getContainer()->get(BackupDestinationSynchronizationRequest::class);
        $this->assertInstanceOf(BackupDestinationSynchronizationRequest::class, $synchronizationRequest);

        return $synchronizationRequest;
    }

    private function getAdapterFactory(): InMemoryBackupDestinationFilesystemAdapterFactory
    {
        $adapterFactory = static::getContainer()->get(BackupDestinationFilesystemAdapterFactoryInterface::class);
        $this->assertInstanceOf(InMemoryBackupDestinationFilesystemAdapterFactory::class, $adapterFactory);

        return $adapterFactory;
    }

    private function getBackupStore(): ConfigurationBackupStore
    {
        $backupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $backupStore);

        return $backupStore;
    }

    private function getMessageBus(): MessageBusInterface
    {
        $messageBus = static::getContainer()->get(MessageBusInterface::class);
        $this->assertInstanceOf(MessageBusInterface::class, $messageBus);

        return $messageBus;
    }

    private function getSchedulerReceiver(): ReceiverInterface
    {
        $receiverLocator = static::getContainer()->get('messenger.receiver_locator');
        $this->assertInstanceOf(ContainerInterface::class, $receiverLocator);
        $schedulerReceiver = $receiverLocator->get(self::SCHEDULER_TRANSPORT_NAME);
        $this->assertInstanceOf(ReceiverInterface::class, $schedulerReceiver);

        return $schedulerReceiver;
    }
}
