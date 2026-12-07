<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\MapConfigurationExporter;
use App\Service\PendingConfigurationImportStore;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\ProgrammableMailerTransport;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationBackupRestoreTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-7d1e5a';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string EXISTING_BACKUP_ID_WITHOUT_FILE = '20261206T090000.000000Z-manual-1maps';

    private const string RESTORE_FROM_FILE_BUTTON_LABEL = 'Restaurer depuis le fichier';

    private const string SAVE_TIME_RULES_BUTTON_LABEL = 'Enregistrer les plages horaires';

    private const string UNREADABLE_CURRENT_CONFIGURATION_ERROR = "La restauration a été refusée : la configuration actuelle ne peut pas être sauvegardée d'abord, car des objets ne peuvent pas être déchiffrés (carte « delivery_van », objet « Van »). La restaurer les perdrait sans retour possible. Cochez « Restaurer même si la configuration actuelle ne peut pas être sauvegardée » pour restaurer quand même.";

    private const string UNREADABLE_REPLACED_CONFIGURATION_WARNING = 'Aucune sauvegarde « Avant restauration » : la configuration remplacée contenait des objets illisibles (carte « delivery_van », objet « Van »).';

    private const string UNDECRYPTABLE_FILE_ERROR = "Le fichier ne peut pas être déchiffré : il est altéré, n'est pas une sauvegarde de cette application, ou a été chiffré avec une autre clé que celle de cette instance (GEOLOC_ENCRYPTION_KEY).";

    private const array FLEET_WITH_SANDBOX_TRUCK = [
        'mapName' => 'fleet',
        'objects' => [['name' => 'Truck', 'enable_sandbox' => true]],
    ];

    private const array DEPOT_WITHOUT_OBJECT = ['mapName' => 'depot'];

    private const string SFTP_DESTINATION_DSN = 'sftp://geoloc:Sftp-Password-Restore-8c2d@backup.example.com/srv/geoloc';
    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';

    private string $geolocDataDirectory = '';

    private string $adminPasswordHash = '';

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testListLinksToTheConfirmationPageWhichRestoresNothing(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $listCrawler = $client->request('GET', '/admin/backups');
        $restoreLink = $listCrawler->filter('tbody tr')->first()->selectLink('Restaurer');
        $this->assertSame('/admin/backups/' . $backup->id . '/restore', $restoreLink->attr('href'));
        $crawler = $client->click($restoreLink->link());

        self::assertResponseIsSuccessful();
        self::assertResponseHasAdministrationSecurityHeaders($client);
        self::assertSelectorTextSame('h1', 'Restaurer la sauvegarde du 06/12/2026 10:00:00 ?');
        self::assertSelectorTextContains(
            'main',
            "Toute la configuration actuelle sera remplacée par celle de la sauvegarde (2 carte(s)). La configuration actuelle est d'abord sauvegardée (« Avant restauration ») quand elle contient des cartes ; si elle ne peut pas l'être, la restauration est refusée.",
        );
        $allowCheckbox = $crawler->filter('input[type="checkbox"][name="allowRestoreWithoutPriorBackup"]');
        $this->assertCount(1, $allowCheckbox);
        $this->assertNull($allowCheckbox->attr('checked'));
        $this->assertSame(
            'Restaurer même si la configuration actuelle ne peut pas être sauvegardée',
            $crawler->filter('label[for="allowRestoreWithoutPriorBackup"]')->text(),
        );
        $this->assertSame('Restaurer', $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin/backups', $crawler->selectLink('Annuler')->attr('href'));
        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Sauvegardes');
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([$backup->id], $this->listBackupIds());
    }

    public function testRestoringThePreviousBackupBringsItBackAndOpenPagesFollowWithoutRestart(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap()]);
        $openPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], new KernelBrowser($client->getKernel()));
        $this->assertTrue($openPage->call('refreshMap')->component()->hasMarkers);
        $previousBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $previousConfigurationJson = $this->getExporter()->exportAsJson();

        static::mockTime(new DateTimeImmutable('2026-12-06 10:05:00'));
        $timeRulesCrawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('fleet') . '/time-rules');
        $this->submitTimeRules($client, $timeRulesCrawler, [[
            'weekdays' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            'mode' => 'closed_all_day',
        ]]);
        self::assertResponseStatusCodeSame(303);
        $this->assertFalse($openPage->call('refreshMap')->component()->hasMarkers);
        $changedConfigurationJson = $this->getExporter()->exportAsJson();
        $this->assertNotSame($previousConfigurationJson, $changedConfigurationJson);

        static::mockTime(new DateTimeImmutable('2026-12-06 10:10:00'));
        $this->confirmRestoreOfBackup($client, $previousBackup);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($previousConfigurationJson, $this->getExporter()->exportAsJson());
        $this->assertTrue($openPage->call('refreshMap')->component()->hasMarkers);
        $backups = $this->getStore()->list();
        $this->assertSame(
            [ConfigurationBackupReason::Restore, ConfigurationBackupReason::BeforeRestore, ConfigurationBackupReason::Modification, ConfigurationBackupReason::Manual],
            array_map(static fn (ConfigurationBackup $backup): ConfigurationBackupReason => $backup->reason, $backups),
        );
        $beforeRestoreBackup = $backups[1];
        $this->assertSame($changedConfigurationJson, $this->getStore()->readDecryptedContents($beforeRestoreBackup->id));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ["La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 carte(s). L'état précédent est dans la sauvegarde « Avant restauration » du 06/12/2026 10:10:00."],
            $this->readFlashMessages($listCrawler, 'status'),
        );
        $this->assertSame([], $this->readFlashMessages($listCrawler, 'alert'));
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());

        static::mockTime(new DateTimeImmutable('2026-12-06 10:15:00'));
        $this->confirmRestoreOfBackup($client, $beforeRestoreBackup);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($changedConfigurationJson, $this->getExporter()->exportAsJson());
        $this->assertFalse($openPage->call('refreshMap')->component()->hasMarkers);
    }

    public function testRestoringIntoAnEmptyConfigurationWritesNoBeforeRestoreBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);

        $this->confirmRestoreOfBackup($client, $backup);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame(
            [ConfigurationBackupReason::Restore, ConfigurationBackupReason::Manual],
            array_map(static fn (ConfigurationBackup $listedBackup): ConfigurationBackupReason => $listedBackup->reason, $this->getStore()->list()),
        );
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            [
                sprintf('La sauvegarde du %s a été restaurée : 1 carte(s).', $this->formatCreatedAt($backup)),
                'Aucune sauvegarde « Avant restauration » : la configuration remplacée ne contenait aucune carte.',
            ],
            $this->readFlashMessages($listCrawler, 'status'),
        );
    }

    public function testAlteredBackupIsRefusedAndChangesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        file_put_contents($this->getBackupFilePath($backup), 'altered contents');
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([$backup->id], $this->listBackupIds());
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ["La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance. La configuration n'a pas été modifiée."],
            $this->readFlashMessages($listCrawler, 'alert'),
        );
        $this->assertStringNotContainsString($this->geolocDataDirectory, (string) $client->getResponse()->getContent());
    }

    public function testBackupRefusedByTheValidationAnswers422WithTheLocatedErrors(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfMaps([['mapName' => 'depot', 'time_ranges' => [['days' => ['Mondy'], 'startTime' => 'open']]]], ConfigurationBackupReason::Manual);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $crawler = $this->confirmRestoreOfBackup($client, $backup);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame('La sauvegarde a été refusée', $crawler->filter('[data-refused-file-errors] h2')->text());
        $this->assertSame(
            ["cartes[0].time_ranges[0].days[0] : « Mondy » n'est pas un jour reconnu."],
            $crawler->filter('[data-refused-file-errors] li')->each(static fn (Crawler $errorItem): string => $errorItem->text()),
        );
        $this->assertCount(1, $crawler->selectButton('Restaurer'));
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([$backup->id], $this->listBackupIds());
    }

    public function testFailureWhileStoringRedirectsWithAnErrorAndKeepsTheConfiguration(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();
        $client->disableReboot();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getEventManager()->addEventListener(
            Events::onFlush,
            new class {
                public function onFlush(): void
                {
                    throw new ConnectionException(PdoDriverException::new(new PDOException('Simulated lost connection')), null);
                }
            },
        );

        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $listCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertSame(["La restauration a échoué : la configuration n'a pas été modifiée."], $this->readFlashMessages($listCrawler, 'alert'));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
    }

    public function testStoredObjectThatCannotBeDecryptedRefusesTheRestoreUntilTheCheckboxIsChecked(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $this->alterStoredQueryParameters('Van');
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $this->confirmRestoreOfBackup($client, $backup);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups/' . $backup->id . '/restore');
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([$backup->id], $this->listBackupIds());
        $confirmationCrawler = $client->followRedirect();
        $this->assertSame([self::UNREADABLE_CURRENT_CONFIGURATION_ERROR], $this->readFlashMessages($confirmationCrawler, 'alert'));

        $restoreForm = $confirmationCrawler->selectButton('Restaurer')->form();
        $allowCheckbox = $restoreForm['allowRestoreWithoutPriorBackup'];
        $this->assertInstanceOf(ChoiceFormField::class, $allowCheckbox);
        $allowCheckbox->tick();
        $client->submit($restoreForm);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            [sprintf('La sauvegarde du %s a été restaurée : 1 carte(s).', $this->formatCreatedAt($backup))],
            $this->readFlashMessages($listCrawler, 'status'),
        );
        $this->assertSame([self::UNREADABLE_REPLACED_CONFIGURATION_WARNING], $this->readFlashMessages($listCrawler, 'alert'));
    }

    public function testRestoringAnEncryptedFileCopiedFromTheBackupsDirectory(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $backedUpConfigurationJson = $this->getExporter()->exportAsJson();
        $copiedBackupContents = (string) file_get_contents($this->getBackupFilePath($backup));
        $this->getStore()->delete($backup->id);
        $this->replaceTheStoredConfigurationWith([self::DEPOT_WITHOUT_OBJECT]);
        $replacedConfigurationJson = $this->getExporter()->exportAsJson();

        $this->submitRestoreFromFile($client, $copiedBackupContents);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($backedUpConfigurationJson, $this->getExporter()->exportAsJson());
        $backups = $this->getStore()->list();
        $this->assertSame(
            [ConfigurationBackupReason::Restore, ConfigurationBackupReason::BeforeRestore],
            array_map(static fn (ConfigurationBackup $listedBackup): ConfigurationBackupReason => $listedBackup->reason, $backups),
        );
        $this->assertSame($replacedConfigurationJson, $this->getStore()->readDecryptedContents($backups[1]->id));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            [sprintf(
                "Le fichier de sauvegarde a été restauré : 2 carte(s). L'état précédent est dans la sauvegarde « Avant restauration » du %s.",
                $this->formatCreatedAt($backups[1]),
            )],
            $this->readFlashMessages($listCrawler, 'status'),
        );
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
        $this->assertSame([], glob($this->geolocDataDirectory . '/pending-imports/*') ?: []);
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $this->readSessionFileContents($client));
    }

    public function testRestoringASnapshotFetchedFromABackupDestinationAfterTheLossOfTheLocalOnes(): void
    {
        $this->prepareDatabaseWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap()]);
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN);
        $client = $this->createLoggedInAdministrationClient();
        // The destination kept in memory lives in the kernel: it must survive from the save to the restore.
        $client->disableReboot();
        $listCrawler = $client->request('GET', '/admin/backups');
        $client->submit($listCrawler->selectButton('Créer une sauvegarde')->form());
        self::assertResponseRedirects('/admin/backups');
        $backedUpConfigurationJson = $this->getExporter()->exportAsJson();
        $adapterFactory = $client->getContainer()->get(BackupDestinationFilesystemAdapterFactoryInterface::class);
        $this->assertInstanceOf(InMemoryBackupDestinationFilesystemAdapterFactory::class, $adapterFactory);
        $remoteFileNames = $adapterFactory->listStoredFileNames(self::SFTP_DESTINATION);
        $this->assertCount(1, $remoteFileNames);
        $fetchedBackupContents = $adapterFactory->getAdapter(self::SFTP_DESTINATION)->read($remoteFileNames[0]);
        foreach ($this->listBackupIds() as $localBackupId) {
            $this->getStore()->delete($localBackupId);
        }
        $this->replaceTheStoredConfigurationWith([self::DEPOT_WITHOUT_OBJECT]);

        $this->submitRestoreFromFile($client, $fetchedBackupContents);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($backedUpConfigurationJson, $this->getExporter()->exportAsJson());
        $restoredCrawler = $client->followRedirect();
        $this->assertStringStartsWith('Le fichier de sauvegarde a été restauré : 2 carte(s).', $this->readFlashMessages($restoredCrawler, 'status')[0] ?? '');
    }

    public function testRestoringTheAttachmentOfABackupEmailAfterTheLossOfTheLocalSnapshots(): void
    {
        $this->prepareDatabaseWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap()]);
        $this->replaceBackupEmailRecipientsEnvironmentValue('ops@example.com');
        $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.fr');
        $client = $this->createLoggedInAdministrationClient();
        $client->disableReboot();
        $listCrawler = $client->request('GET', '/admin/backups');
        $client->submit($listCrawler->selectButton('Créer une sauvegarde')->form());
        self::assertResponseRedirects('/admin/backups');
        $backedUpConfigurationJson = $this->getExporter()->exportAsJson();
        $mailerTransport = $client->getContainer()->get(ProgrammableMailerTransport::class);
        $this->assertInstanceOf(ProgrammableMailerTransport::class, $mailerTransport);
        $sentEmails = $mailerTransport->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $attachments = $sentEmails[0]->getAttachments();
        $this->assertCount(1, $attachments);
        $attachedBackupContents = $attachments[0]->getBody();
        foreach ($this->listBackupIds() as $localBackupId) {
            $this->getStore()->delete($localBackupId);
        }
        $this->replaceTheStoredConfigurationWith([self::DEPOT_WITHOUT_OBJECT]);

        $this->submitRestoreFromFile($client, $attachedBackupContents);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($backedUpConfigurationJson, $this->getExporter()->exportAsJson());
        $restoredCrawler = $client->followRedirect();
        $this->assertStringStartsWith('Le fichier de sauvegarde a été restauré : 2 carte(s).', $this->readFlashMessages($restoredCrawler, 'status')[0] ?? '');
    }

    public function testFileRestoreWithoutTheConfirmationIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $crawler = $this->submitRestoreFromFile($client, $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]), confirmReplacement: false);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cochez la confirmation pour restaurer.', $crawler->filter('main')->text());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds());
    }

    public function testFileRestoreWithoutAFileIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $crawler = $client->request('GET', '/admin/backups');
        $restoreForm = $crawler->selectButton(self::RESTORE_FROM_FILE_BUTTON_LABEL)->form();
        $confirmCheckbox = $restoreForm['configuration_backup_restore[confirmReplacement]'];
        $this->assertInstanceOf(ChoiceFormField::class, $confirmCheckbox);
        $confirmCheckbox->tick();

        $crawler = $client->submit($restoreForm);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Choisissez un fichier de sauvegarde.', $crawler->filter('main')->text());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function undecryptableFileKindProvider(): iterable
    {
        yield 'altered backup' => ['altered backup'];
        yield 'backup encrypted with another key' => ['another key'];
        yield 'pending import file' => ['pending import'];
        yield 'plain JSON' => ['plain json'];
    }

    #[DataProvider('undecryptableFileKindProvider')]
    public function testFileThatCannotBeDecryptedIsRefusedAndChangesNothing(string $undecryptableFileKind): void
    {
        $this->prepareDatabaseWithMaps([$this->buildDeliveryVanMap()]);
        $encryptedWithAnotherKey = 'another key' === $undecryptableFileKind ? $this->encryptWithAnotherKey('[{"mapName":"depot"}]') : '';
        $client = $this->createLoggedInAdministrationClient();
        $uploadedContents = match ($undecryptableFileKind) {
            'altered backup' => $this->alterLastByte($this->encryptMaps([self::DEPOT_WITHOUT_OBJECT])),
            'another key' => $encryptedWithAnotherKey,
            'pending import' => $this->readPendingImportFileContents('[{"mapName":"depot"}]'),
            'plain json' => '[{"mapName":"depot"}]',
        };
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $crawler = $this->submitRestoreFromFile($client, $uploadedContents);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([self::UNDECRYPTABLE_FILE_ERROR], $crawler->filter('[data-refused-file-errors] li')->each(
            static fn (Crawler $errorItem): string => $errorItem->text(),
        ));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds());
    }

    public function testEmptyFileIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);

        $crawler = $this->submitRestoreFromFile($client, '');

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Le fichier est vide.', $crawler->filter('main')->text());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds());
    }

    public function testFileRefusedByTheValidationAnswers422WithTheLocatedErrors(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $crawler = $this->submitRestoreFromFile($client, $this->getFileEncrypter()->encryptContents('[]'));

        self::assertResponseStatusCodeSame(422);
        $this->assertSame('Le fichier a été refusé', $crawler->filter('[data-refused-file-errors] h3')->text());
        $this->assertSame(['fichier : Le fichier ne contient aucune carte.'], $crawler->filter('[data-refused-file-errors] li')->each(
            static fn (Crawler $errorItem): string => $errorItem->text(),
        ));
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds());
    }

    public function testFileRestoreIsRefusedWhenTheBeforeRestoreBackupCannotBeWritten(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $encryptedContents = $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]);
        touch($this->geolocDataDirectory . '/backups');
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $this->submitRestoreFromFile($client, $encryptedContents);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ["La restauration a été refusée : la sauvegarde « Avant restauration » n'a pas pu être écrite. La configuration n'a pas été modifiée."],
            $this->readFlashMessages($listCrawler, 'alert'),
        );
    }

    public function testFileRestoreWithAnObjectThatCannotBeDecryptedIsRefusedUntilTheCheckboxIsChecked(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $encryptedContents = $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]);
        $this->alterStoredQueryParameters('Van');
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $this->submitRestoreFromFile($client, $encryptedContents);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([], $this->listBackupIds());
        $listCrawler = $client->followRedirect();
        $this->assertSame([self::UNREADABLE_CURRENT_CONFIGURATION_ERROR], $this->readFlashMessages($listCrawler, 'alert'));

        $this->submitRestoreFromFile($client, $encryptedContents, allowRestoreWithoutPriorBackup: true);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $listCrawler = $client->followRedirect();
        $this->assertSame(['Le fichier de sauvegarde a été restauré : 1 carte(s).'], $this->readFlashMessages($listCrawler, 'status'));
        $this->assertSame([self::UNREADABLE_REPLACED_CONFIGURATION_WARNING], $this->readFlashMessages($listCrawler, 'alert'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTokenKindProvider(): iterable
    {
        yield 'no token' => ['none'];
        yield 'forged token' => ['forged'];
        yield 'token of another backup' => ['another backup'];
    }

    #[DataProvider('refusedTokenKindProvider')]
    public function testRestoreWithoutAValidTokenIsRefused(string $refusedTokenKind): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $otherBackup = $this->writeBackupOfMaps([self::FLEET_WITH_SANDBOX_TRUCK], ConfigurationBackupReason::Manual);
        $targetedBackup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $postedParameters = match ($refusedTokenKind) {
            'none' => [],
            'forged' => ['_token' => 'forged'],
            'another backup' => ['_token' => $this->readRestoreTokenOfBackup($client, $otherBackup)],
        };

        $client->request('POST', '/admin/backups/' . $targetedBackup->id . '/restore', $postedParameters);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups/' . $targetedBackup->id . '/restore');
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(2, $this->listBackupIds());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', 'La restauration a été refusée : le formulaire a expiré. Recommencez.');
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refusedFormTokenProvider(): iterable
    {
        yield 'no token' => [[]];
        yield 'forged token' => [['_token' => 'forged']];
    }

    /**
     * @param array<string, string> $postedTokenParameters
     */
    #[DataProvider('refusedFormTokenProvider')]
    public function testFileRestoreWithoutAValidTokenIsRefused(array $postedTokenParameters): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $uploadedFile = new UploadedFile($this->writeUploadedFile($this->encryptMaps([self::DEPOT_WITHOUT_OBJECT])), 'backup.json.enc', 'application/octet-stream', null, true);

        $crawler = $client->request(
            'POST',
            '/admin/backups/restore-from-file',
            ['configuration_backup_restore' => ['confirmReplacement' => '1', ...$postedTokenParameters]],
            ['configuration_backup_restore' => ['backupFile' => $uploadedFile]],
        );

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Le formulaire a expiré. Rechargez la page et recommencez.', $crawler->filter('main')->text());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forgedBackupRequestProvider(): iterable
    {
        $forgedBackupIds = [
            'parent directory' => '..%2Fx',
            'absolute path' => '%2Fetc%2Fpasswd',
            'unknown reason' => '20261206T090000.000000Z-unknown-1maps',
            'well-formed id without file' => self::EXISTING_BACKUP_ID_WITHOUT_FILE,
        ];

        foreach ($forgedBackupIds as $forgedBackupIdLabel => $forgedBackupId) {
            yield 'GET restore, ' . $forgedBackupIdLabel => ['GET', '/admin/backups/' . $forgedBackupId . '/restore'];
            yield 'POST restore, ' . $forgedBackupIdLabel => ['POST', '/admin/backups/' . $forgedBackupId . '/restore'];
        }
    }

    #[DataProvider('forgedBackupRequestProvider')]
    public function testForgedBackupIdAnswersNotFound(string $httpMethod, string $path): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $client->request($httpMethod, $path);

        self::assertResponseStatusCodeSame(404);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(1, $this->listBackupIds());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function protectedRequestProvider(): iterable
    {
        yield 'GET restore' => ['GET', '/admin/backups/' . self::EXISTING_BACKUP_ID_WITHOUT_FILE . '/restore'];
        yield 'POST restore' => ['POST', '/admin/backups/' . self::EXISTING_BACKUP_ID_WITHOUT_FILE . '/restore'];
        yield 'POST restore from file' => ['POST', '/admin/backups/restore-from-file'];
    }

    #[DataProvider('protectedRequestProvider')]
    public function testAnonymousVisitorIsSentToTheLoginPage(string $httpMethod, string $path): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request($httpMethod, $path);

        self::assertResponseRedirects('/admin/login');
    }

    #[DataProvider('protectedRequestProvider')]
    public function testJsonModeAnswersNotFound(string $httpMethod, string $path): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request($httpMethod, $path);

        self::assertResponseStatusCodeSame(404);
    }

    private function confirmRestoreOfBackup(KernelBrowser $client, ConfigurationBackup $backup): Crawler
    {
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        return $client->submit($confirmationCrawler->selectButton('Restaurer')->form());
    }

    private function submitRestoreFromFile(
        KernelBrowser $client,
        string $uploadedContents,
        bool $confirmReplacement = true,
        bool $allowRestoreWithoutPriorBackup = false,
    ): Crawler {
        $crawler = $client->request('GET', '/admin/backups');
        $restoreForm = $crawler->selectButton(self::RESTORE_FROM_FILE_BUTTON_LABEL)->form();

        $backupFileField = $restoreForm['configuration_backup_restore[backupFile]'];
        $this->assertInstanceOf(FileFormField::class, $backupFileField);
        $backupFileField->upload($this->writeUploadedFile($uploadedContents));

        $confirmCheckbox = $restoreForm['configuration_backup_restore[confirmReplacement]'];
        $this->assertInstanceOf(ChoiceFormField::class, $confirmCheckbox);
        if ($confirmReplacement) {
            $confirmCheckbox->tick();
        }

        $allowCheckbox = $restoreForm['configuration_backup_restore[allowRestoreWithoutPriorBackup]'];
        $this->assertInstanceOf(ChoiceFormField::class, $allowCheckbox);
        if ($allowRestoreWithoutPriorBackup) {
            $allowCheckbox->tick();
        }

        return $client->submit($restoreForm);
    }

    /**
     * @param array<int|string, array<string, mixed>> $timeRules
     */
    private function submitTimeRules(KernelBrowser $client, Crawler $crawler, array $timeRules): void
    {
        $form = $crawler->selectButton(self::SAVE_TIME_RULES_BUTTON_LABEL)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['time_rules']['timeRules'] = $timeRules;

        $client->request('POST', $form->getUri(), $phpValues);
    }

    private function readRestoreTokenOfBackup(KernelBrowser $client, ConfigurationBackup $backup): string
    {
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        return (string) $confirmationCrawler->filter('input[name="_token"]')->attr('value');
    }

    /**
     * @return list<string>
     */
    private function readFlashMessages(Crawler $crawler, string $flashRole): array
    {
        return $crawler->filter(sprintf('body > p[role="%s"]', $flashRole))->each(static fn (Crawler $flash): string => $flash->text());
    }

    private function writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason $reason): ConfigurationBackup
    {
        $plainConfigurationJson = $this->getExporter()->exportAsJson();
        /** @var list<mixed> $exportedMapConfigurations */
        $exportedMapConfigurations = json_decode($plainConfigurationJson, true, flags: JSON_THROW_ON_ERROR);

        return $this->writeBackup($plainConfigurationJson, $reason, count($exportedMapConfigurations));
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function writeBackupOfMaps(array $pivotMapConfigurations, ConfigurationBackupReason $reason): ConfigurationBackup
    {
        return $this->writeBackup(json_encode($pivotMapConfigurations, JSON_THROW_ON_ERROR), $reason, count($pivotMapConfigurations));
    }

    private function writeBackup(string $plainConfigurationJson, ConfigurationBackupReason $reason, int $mapCount): ConfigurationBackup
    {
        $store = $this->getStore();

        return $store->runExclusively(
            static fn (): ConfigurationBackup => $store->write($plainConfigurationJson, $reason, $mapCount),
        );
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function replaceTheStoredConfigurationWith(array $pivotMapConfigurations): void
    {
        $this->getDatabaseConnection()->executeStatement('DELETE FROM map_definition');
        $this->storeMapConfigurations($pivotMapConfigurations);
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function encryptMaps(array $pivotMapConfigurations): string
    {
        return $this->getFileEncrypter()->encryptContents(json_encode($pivotMapConfigurations, JSON_THROW_ON_ERROR));
    }

    /**
     * Call it before the client is created: it boots a kernel with another key, then gives the default key back.
     */
    private function encryptWithAnotherKey(string $plainContents): string
    {
        $defaultEncryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'];
        $this->assertIsString($defaultEncryptionKey);

        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();
        $encryptedContents = $this->getFileEncrypter()->encryptContents($plainContents);
        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue($defaultEncryptionKey);

        return $encryptedContents;
    }

    private function readPendingImportFileContents(string $plainContents): string
    {
        $pendingImportStore = static::getContainer()->get(PendingConfigurationImportStore::class);
        $this->assertInstanceOf(PendingConfigurationImportStore::class, $pendingImportStore);
        $pendingImportId = $pendingImportStore->save($plainContents);

        return (string) file_get_contents($this->geolocDataDirectory . '/pending-imports/' . $pendingImportId . '.json.enc');
    }

    private function alterLastByte(string $contents): string
    {
        return substr($contents, 0, -1) . chr(ord($contents[-1]) ^ 0x01);
    }

    private function writeUploadedFile(string $fileContents): string
    {
        $uploadDirectory = $this->geolocDataDirectory . '/uploads';
        if (!is_dir($uploadDirectory)) {
            mkdir($uploadDirectory);
        }

        $filePath = $uploadDirectory . '/' . uniqid('backup_', true) . '.json.enc';
        file_put_contents($filePath, $fileContents);

        return $filePath;
    }

    private function readSessionFileContents(KernelBrowser $client): string
    {
        $sessionId = $client->getRequest()->getSession()->getId();
        $sessionFilePath = $client->getKernel()->getCacheDir() . '/sessions/' . $sessionId . '.mocksess';
        $this->assertFileExists($sessionFilePath);

        return (string) file_get_contents($sessionFilePath);
    }

    /**
     * @return list<string> newest first
     */
    private function listBackupIds(): array
    {
        return array_map(static fn (ConfigurationBackup $backup): string => $backup->id, $this->getStore()->list());
    }

    private function formatCreatedAt(ConfigurationBackup $backup): string
    {
        return $backup->formatCreatedAt((new DateTimeImmutable())->getTimezone());
    }

    private function getBackupFilePath(ConfigurationBackup $backup): string
    {
        return $this->geolocDataDirectory . '/backups/' . $backup->id . '.json.enc';
    }

    private function fetchMapId(string $mapName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', [$mapName]);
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

    private function getFileEncrypter(): FileEncrypter
    {
        $fileEncrypter = static::getContainer()->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);

        return $fileEncrypter;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDeliveryVanMap(): array
    {
        return [
            'mapName' => 'delivery_van',
            'objects' => [
                ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_API_KEY], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function createLoggedInAdministrationClientWithMaps(array $pivotMapConfigurations): KernelBrowser
    {
        $this->prepareDatabaseWithMaps($pivotMapConfigurations);

        return $this->createLoggedInAdministrationClient();
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function prepareDatabaseWithMaps(array $pivotMapConfigurations): void
    {
        $this->geolocDataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->adminPasswordHash = self::hashAdminPassword();
        $this->replaceAdminPasswordHashEnvironmentValue($this->adminPasswordHash);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations($pivotMapConfigurations);
        self::ensureKernelShutdown();
    }

    private function createLoggedInAdministrationClient(): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser(new InMemoryUser('admin', $this->adminPasswordHash, ['ROLE_ADMIN']), 'admin');

        return $client;
    }
}
