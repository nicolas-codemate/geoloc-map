<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\ConfigurationBackupRecorder;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

class AdministrationBackupDestinationSendTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SFTP_DESTINATION_DSN = 'sftp://geoloc:Sftp-Password-Admin-Send-1d7a@backup.example.com/srv/geoloc';
    private const string S3_DESTINATION_DSN = 's3://AKIAADMINSENDTEST:S3-Secret-Admin-Send-5e2c@geoloc-backups/production?region=eu-west-3';

    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';
    private const string S3_DESTINATION = 's3://s3.eu-west-3.amazonaws.com/geoloc-backups/production';

    private const array FLEET_WITH_A_SANDBOX_OBJECT = [
        'mapName' => 'fleet',
        'objects' => [['name' => 'Truck', 'enable_sandbox' => true]],
    ];

    private string $geolocDataDirectory = '';

    private string $maximumExecutionTimeBeforeTest;

    protected function setUp(): void
    {
        $this->maximumExecutionTimeBeforeTest = (string) ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        set_time_limit((int) $this->maximumExecutionTimeBeforeTest);

        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testAdministrationSavePutsTheSnapshotOnEachDestinationAfterTheResponse(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoDestinations();

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertSame($backupFileNames, $this->getAdapterFactory($client)->listStoredFileNames(self::SFTP_DESTINATION));
        $this->assertSame($backupFileNames, $this->getAdapterFactory($client)->listStoredFileNames(self::S3_DESTINATION));
        $this->assertSame($this->maximumExecutionTimeBeforeTest, ini_get('max_execution_time'), 'The time limit of the send does not outlive the send.');
    }

    public function testFailingDestinationKeepsTheSuccessMessageAndTheOtherDestinationReceivesTheSnapshot(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoDestinations();
        $this->getAdapterFactory($client)->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([], $this->getAdapterFactory($client)->listStoredFileNames(self::SFTP_DESTINATION));
        $this->assertSame($this->findBackupFileNames(), $this->getAdapterFactory($client)->listStoredFileNames(self::S3_DESTINATION));
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame('La carte « fleet » a été modifiée.', $redirectedCrawler->filter('p[role="status"]')->text());
        $this->assertCount(0, $redirectedCrawler->filter('p[role="alert"]'));
    }

    public function testPublicMapPageSendsNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoDestinations(withSnapshotWrittenBeforehand: true);
        $this->assertCount(1, $this->findBackupFileNames());

        $client->request('GET', '/fleet');

        self::assertResponseIsSuccessful();
        $this->assertSame([], $this->getAdapterFactory($client)->listStoredFileNames(self::SFTP_DESTINATION));
        $this->assertSame([], $this->getAdapterFactory($client)->listStoredFileNames(self::S3_DESTINATION));
        $this->assertFileDoesNotExist($this->geolocDataDirectory . '/backup-destination-status.json');
    }

    private function saveFleetZoomLevel(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('fleet') . '/edit');
        $client->submit($crawler->selectButton('Enregistrer')->form(['map_settings[defaultZoomLevel]' => '15']));
    }

    /**
     * @return list<string>
     */
    private function findBackupFileNames(): array
    {
        $backupFilePaths = glob($this->geolocDataDirectory . '/backups/*.json.enc');
        $this->assertIsArray($backupFilePaths);

        return array_map(basename(...), $backupFilePaths);
    }

    private function fetchMapId(string $mapName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', [$mapName]);
    }

    private function getAdapterFactory(KernelBrowser $client): InMemoryBackupDestinationFilesystemAdapterFactory
    {
        $adapterFactory = $client->getContainer()->get(BackupDestinationFilesystemAdapterFactoryInterface::class);
        $this->assertInstanceOf(InMemoryBackupDestinationFilesystemAdapterFactory::class, $adapterFactory);

        return $adapterFactory;
    }

    /**
     * The client keeps its kernel between requests, so the destinations kept in memory survive the redirect.
     */
    private function createLoggedInAdministrationClientWithTwoDestinations(bool $withSnapshotWrittenBeforehand = false): KernelBrowser
    {
        $this->geolocDataDirectory = $this->useTemporarySqliteDatabase('database');
        $adminPasswordHash = self::hashAdminPassword();
        $this->replaceAdminPasswordHashEnvironmentValue($adminPasswordHash);
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN . ' ' . self::S3_DESTINATION_DSN);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([self::FLEET_WITH_A_SANDBOX_OBJECT]);
        if ($withSnapshotWrittenBeforehand) {
            $recorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
            $this->assertInstanceOf(ConfigurationBackupRecorder::class, $recorder);
            $recording = $recorder->record(ConfigurationBackupReason::Manual);
            $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recording->status);
        }
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser(new InMemoryUser('admin', $adminPasswordHash, ['ROLE_ADMIN']), 'admin');

        return $client;
    }
}
