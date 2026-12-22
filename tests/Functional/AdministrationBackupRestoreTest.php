<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Model\ConfigurationBackup;
use App\Model\PivotMessages;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\MapConfigurationExporter;
use App\Service\PendingConfigurationImportStore;
use App\Tests\Support\AdministrationPageAssertionsTrait;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\BackupStoreWithUnreadableFilesTrait;
use App\Tests\Support\ConfigurationBackupIdsTrait;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\ErrorSummaryAssertionsTrait;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\ProgrammableMailerTransport;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationBackupRestoreTest extends WebTestCase
{
    use AdministrationPageAssertionsTrait;
    use AdministrationSecurityHeadersAssertionsTrait;
    use BackupStoreWithUnreadableFilesTrait;
    use ClockSensitiveTrait;
    use ConfigurationBackupIdsTrait;
    use DeliveryVanMapTrait;
    use ErrorSummaryAssertionsTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-7d1e5a';

    private const string CURRENT_API_KEY = 'current-api-key-4b9f02';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string EXISTING_BACKUP_ID_WITHOUT_FILE = '20261206T090000.000000Z-manual-1maps';

    private const string RESTORE_FROM_FILE_BUTTON_LABEL = "Voir l'aperçu";

    private const string FILE_RESTORE_PREVIEW_PATH = '/admin/backups/restore-from-file/preview';

    private const string SAVE_TIME_RULES_BUTTON_LABEL = 'Enregistrer les règles horaires';

    private const string UNREADABLE_CURRENT_CONFIGURATION_ERROR = "La restauration a été refusée : la configuration actuelle ne peut pas être sauvegardée d'abord, car des objets ne peuvent pas être déchiffrés (carte « delivery_van », objet « Van »). La restaurer les perdrait sans retour possible. Cochez « Restaurer sans sauvegarder la configuration actuelle » pour restaurer quand même.";

    private const string UNREADABLE_REPLACED_CONFIGURATION_WARNING = 'Aucune sauvegarde « Avant restauration » : la configuration remplacée contenait des objets illisibles (carte « delivery_van », objet « Van »).';

    private const string UNREADABLE_CURRENT_CONFIGURATION_DESCRIPTION = "La configuration actuelle ne peut pas être sauvegardée d'abord, car des objets ne peuvent pas être déchiffrés (carte « delivery_van », objet « Van »). Restaurer sans la sauvegarder les perdrait sans retour possible.";

    private const string RESTORE_WITHOUT_PRIOR_BACKUP_CONSEQUENCE = 'La configuration actuelle sera perdue définitivement.';

    private const string CONFIGURATION_CHANGED_SINCE_THE_PREVIEW_ERROR = "La configuration a changé depuis l'aperçu : rien n'a été remplacé. Recommencez pour voir le nouvel aperçu.";

    private const string FILE_CHANGED_CONFIGURATION_ERROR = "La configuration a changé depuis le dépôt du fichier : rien n'a été remplacé. Déposez à nouveau le fichier.";

    private const string UNDECRYPTABLE_FILE_ERROR = "Le fichier ne peut pas être déchiffré : il est altéré, n'est pas une sauvegarde de cette application, ou a été chiffré avec une autre clé que celle de cette instance (GEOLOC_ENCRYPTION_KEY).";

    private const array FLEET_WITH_SANDBOX_TRUCK = [
        'mapName' => 'fleet',
        'objects' => [['name' => 'Truck', 'enable_sandbox' => true]],
    ];

    private const array DAYS_REFUSED_BY_THE_VALIDATION = ['mapName' => 'depot', 'time_ranges' => [['days' => ['Mondy'], 'startTime' => 'open']]];

    private const string DAYS_REFUSED_BY_THE_VALIDATION_ERROR = "Carte « depot » (1re du fichier), time_ranges[0].days[0] : « Mondy » n'est pas un jour reconnu.";

    private const array DEPOT_WITHOUT_OBJECT = [
        'mapName' => 'depot',
        'default_latitude' => 48.85,
        'default_longitude' => 2.35,
        'default_zoom_level' => 12,
        'refresh_interval' => 5000,
        'last_known_position_max_age' => 600,
        'objects' => [],
    ];

    private const array MAP_HOLDING_THE_VALUES_THE_JSON_MODE_KEEPS = [
        'mapName' => 'my car',
        'default_latitude' => 48.85,
        'default_longitude' => 2.35,
        'default_zoom_level' => 12,
        'refresh_interval' => 1500,
        'last_known_position_max_age' => 90,
        'objects' => [['name' => 'Van', 'url' => '/api/van', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng']],
    ];

    private const string SFTP_DESTINATION_DSN = 'sftp://geoloc:Sftp-Password-Restore-8c2d@backup.example.com/srv/geoloc';
    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testListLinksToTheConfirmationPageWhichPreviewsTheChangesAndRestoresNothing(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $this->replaceTheStoredConfigurationWith([$this->buildDeliveryVanMap(self::CURRENT_API_KEY), self::DEPOT_WITHOUT_OBJECT]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $listCrawler = $client->request('GET', '/admin/backups');
        $restoreLink = $listCrawler->filter('tbody tr')->first()->selectLink('Restaurer');
        $this->assertSame('/admin/backups/' . $backup->id . '/restore', $restoreLink->attr('href'));
        $crawler = $client->click($restoreLink->link());

        self::assertResponseIsSuccessful();
        self::assertResponseHasAdministrationSecurityHeaders($client);
        self::assertSelectorTextSame('h1', 'Restaurer la sauvegarde du 06/12/2026 10:00:00 ?');
        self::assertSelectorTextContains(
            'main',
            "Toute la configuration actuelle sera remplacée par celle de la sauvegarde (2 cartes). La configuration actuelle est d'abord sauvegardée (« Avant restauration ») quand elle contient des cartes ; si elle ne peut pas l'être, la restauration est refusée.",
        );
        $this->assertSame(['depot'], $this->readPreviewMapNames($crawler, 'deleted'));
        $this->assertSame(['fleet'], $this->readPreviewMapNames($crawler, 'added'));
        $this->assertSame(['delivery_van'], $this->readPreviewMapNames($crawler, 'modified'));
        $this->assertSame(
            ['objet « Van » : paramètre « api_key » modifié'],
            $crawler->filter('[data-preview-maps="modified"] [data-preview-map-changes] li')->each(static fn (Crawler $changeItem): string => $changeItem->text()),
        );
        $this->assertCount(0, $crawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));
        $restoreForm = $crawler->filter('main > section > form.form-stack');
        $this->assertCount(1, $restoreForm);
        $this->assertSame($fingerprintBeforeRestore, $restoreForm->filter('input[type="hidden"][name="configurationFingerprint"]')->attr('value'));
        $this->assertSame('Restaurer', $restoreForm->filter('.button-row button.danger')->text());
        $this->assertSame('/admin/backups', $restoreForm->filter('.button-row')->selectLink('Annuler')->attr('href'));
        $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($restoreForm);
        $this->assertBreadcrumbLeadsBackTo($crawler, 'Sauvegardes', '/admin/backups', 'Restauration');
        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Sauvegardes');
        $pageContents = (string) $client->getResponse()->getContent();
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $pageContents);
        $this->assertStringNotContainsString(self::CURRENT_API_KEY, $pageContents);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([$backup->id], $this->listBackupIds($this->getStore()));
    }

    public function testRestoringThePreviousBackupBringsItBackAndOpenPagesFollowWithoutRestart(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $openPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], new KernelBrowser($client->getKernel()));
        $this->assertTrue($openPage->call('refreshMap')->component()->hasMarkers);
        $previousBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $previousConfigurationJson = $this->getExporter()->exportAsJson();

        static::mockTime(new DateTimeImmutable('2026-12-06 10:05:00'));
        $timeRulesCrawler = $client->request('GET', '/admin/maps/fleet/time-rules');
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
            [ConfigurationBackupReason::Restore, ConfigurationBackupReason::Modification, ConfigurationBackupReason::Manual],
            array_map(static fn (ConfigurationBackup $backup): ConfigurationBackupReason => $backup->reason, $backups),
        );
        $changedConfigurationBackup = $backups[1];
        $this->assertSame($changedConfigurationJson, $this->getStore()->readDecryptedContents($changedConfigurationBackup->id));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ["La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 cartes. L'état précédent est dans la sauvegarde « Modification » du 06/12/2026 10:05:00."],
            $this->readFlashMessages($listCrawler, 'status'),
        );
        $this->assertSame([], $this->readFlashMessages($listCrawler, 'alert'));
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());

        static::mockTime(new DateTimeImmutable('2026-12-06 10:15:00'));
        $this->confirmRestoreOfBackup($client, $changedConfigurationBackup);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($changedConfigurationJson, $this->getExporter()->exportAsJson());
        $this->assertFalse($openPage->call('refreshMap')->component()->hasMarkers);
    }

    public function testTheAdministrationAddressOfAMapStaysValidAfterARestore(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK]);
        $fleetIdBeforeRestore = $this->fetchMapId('fleet');
        $client->request('GET', '/admin/maps/fleet/edit');
        self::assertResponseIsSuccessful();
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $this->confirmRestoreOfBackup($client, $backup);

        self::assertResponseRedirects('/admin/backups');
        $this->assertNotSame($fleetIdBeforeRestore, $this->fetchMapId('fleet'));
        $client->request('GET', '/admin/maps/fleet/edit');
        self::assertResponseIsSuccessful();
    }

    public function testRestoringABackupWithAnIgnoredKeyShowsTheWarningAfterTheRestore(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK]);
        $backup = $this->writeBackupOfMaps([[...self::DEPOT_WITHOUT_OBJECT, 'color' => 'red']], ConfigurationBackupReason::Manual);

        $this->confirmRestoreOfBackup($client, $backup);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ['Avertissement : Carte « depot » (1re du fichier) : la clé « color » est inconnue et sera ignorée.'],
            $this->readFlashMessages($listCrawler, 'alert'),
        );
        $this->assertCount(1, $this->readFlashMessages($listCrawler, 'status'));
    }

    public function testBackupHoldingTheValuesTheJsonModeKeepsIsPreviewedWithItsWarningsThenRestored(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK]);
        $backup = $this->writeBackupOfMaps([self::MAP_HOLDING_THE_VALUES_THE_JSON_MODE_KEEPS], ConfigurationBackupReason::Initial);

        $previewCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        self::assertResponseIsSuccessful();
        $this->assertSame([], $previewCrawler->filter('[data-refused-file-errors] li')->each(static fn (Crawler $e): string => $e->text()));
        $this->assertCount(1, $previewCrawler->selectButton('Restaurer'));
        $this->assertSame(['my car'], $this->readPreviewMapNames($previewCrawler, 'added'));
        $previewWarnings = $this->readPreviewWarnings($previewCrawler);
        $this->assertCount(4, $previewWarnings);
        $this->assertStringContainsString(sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'my car'), $previewWarnings[0]);
        $this->assertStringContainsString(PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE, $previewWarnings[1]);
        $this->assertStringContainsString('Ces valeurs seront restaurées', $previewCrawler->filter('main')->text());

        $client->submit($previewCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['my car'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame(1500, $this->fetchStoredRefreshIntervalOfMap('my car'));
        $alertMessages = $this->readFlashMessages($client->followRedirect(), 'alert');
        $this->assertCount(4, $alertMessages);
        foreach ($alertMessages as $alertMessage) {
            $this->assertStringStartsWith('Avertissement : ', $alertMessage);
        }
    }

    public function testBackupHoldingAKeptValueShowsTheChangeAgainstACorrectedValueThenRestoresTheKeptValue(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([[...self::MAP_HOLDING_THE_VALUES_THE_JSON_MODE_KEEPS, 'refresh_interval' => 2000]]);
        $backup = $this->writeBackupOfMaps([self::MAP_HOLDING_THE_VALUES_THE_JSON_MODE_KEEPS], ConfigurationBackupReason::Initial);

        $previewCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        self::assertResponseIsSuccessful();
        $changesText = implode(' ', $previewCrawler->filter('[data-preview-map-changes] li')->each(static fn (Crawler $change): string => $change->text()));
        $this->assertStringContainsString('1,5 seconde', $changesText);
        $this->assertStringContainsString('2 secondes', $changesText);

        $client->submit($previewCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(1500, $this->fetchStoredRefreshIntervalOfMap('my car'));
    }

    public function testEncryptedBackupFileHoldingTheValuesTheJsonModeKeepsIsRestored(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK]);

        $this->submitRestoreFromFile($client, $this->encryptMaps([self::MAP_HOLDING_THE_VALUES_THE_JSON_MODE_KEEPS]));

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['my car'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(4, $this->readFlashMessages($client->followRedirect(), 'alert'));
    }

    public function testPlainBackupFileHoldingTheValuesTheJsonModeKeepsIsPreviewedThenRestored(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK]);

        $this->uploadBackupFile($client, json_encode([self::MAP_HOLDING_THE_VALUES_THE_JSON_MODE_KEEPS], JSON_THROW_ON_ERROR));

        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertCount(4, $this->readPreviewWarnings($previewCrawler));
        $client->submit($previewCrawler->selectButton('Restaurer')->form());
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['my car'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testBackupHoldingAKeptValueAndAnotherInvalidValueIsStillRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK]);
        $backup = $this->writeBackupOfMaps(
            [[...self::MAP_HOLDING_THE_VALUES_THE_JSON_MODE_KEEPS, 'default_zoom_level' => 'far']],
            ConfigurationBackupReason::Manual,
        );

        $refusedCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        $this->assertCount(1, $refusedCrawler->filter('[data-refused-file-errors]'));
        $this->assertCount(0, $refusedCrawler->selectButton('Restaurer'));
    }

    public function testRefusedRestoreShowsTheIgnoredKeyInThePreviewOnly(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([[...self::DEPOT_WITHOUT_OBJECT, 'color' => 'red']], ConfigurationBackupReason::Manual);
        $this->alterStoredQueryParameters('Van');

        $this->confirmRestoreOfBackup($client, $backup);

        self::assertResponseRedirects('/admin/backups/' . $backup->id . '/restore');
        $confirmationCrawler = $client->followRedirect();
        $this->assertSame([self::UNREADABLE_CURRENT_CONFIGURATION_ERROR], $this->readFlashMessages($confirmationCrawler, 'alert'));
        $this->assertSame(
            ['Carte « depot » (1re du fichier) : la clé « color » est inconnue et sera ignorée.'],
            $confirmationCrawler->filter('[data-import-warnings] li')->each(static fn (Crawler $warningItem): string => $warningItem->text()),
        );
    }

    public function testRestoringIntoAnEmptyConfigurationWritesNoBeforeRestoreBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);

        $this->confirmRestoreOfBackup($client, $backup);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame(
            [ConfigurationBackupReason::Manual],
            array_map(static fn (ConfigurationBackup $listedBackup): ConfigurationBackupReason => $listedBackup->reason, $this->getStore()->list()),
        );
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            [
                sprintf('La sauvegarde du %s a été restaurée : 1 carte.', $this->formatCreatedAt($backup)),
                'Aucune sauvegarde « Avant restauration » : la configuration remplacée ne contenait aucune carte.',
            ],
            $this->readFlashMessages($listCrawler, 'status'),
        );
    }

    public function testAlteredBackupIsRefusedAndChangesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        $this->assertSame([$backup->id], $this->listBackupIds($this->getStore()));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ["La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance. La configuration n'a pas été modifiée."],
            $this->readFlashMessages($listCrawler, 'alert'),
        );
        $this->assertStringNotContainsString($this->getTemporarySqliteDirectory(), (string) $client->getResponse()->getContent());
    }

    public function testBackupThatCannotBeReadTellsToCheckThePermissionsAndChangesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], keepKernelBetweenRequests: true);
        $backupFilesystem = $this->useBackupStoreWithUnreadableFiles();
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $backupFilesystem->makeUnreadable($this->getBackupFilePath($backup));
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects('/admin/backups', 303);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame(
            ["La sauvegarde ne peut pas être lue : vérifiez les droits de son fichier sur le serveur. La configuration n'a pas été modifiée."],
            $this->readFlashMessages($client->followRedirect(), 'alert'),
        );

        $previewCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            ['La sauvegarde ne peut pas être lue : vérifiez les droits de son fichier sur le serveur.'],
            $previewCrawler->filter('[data-refused-file-errors] li')->each(static fn (Crawler $errorItem): string => $errorItem->text()),
        );
        $this->assertCount(0, $previewCrawler->filter('main form'));
        $this->assertStringNotContainsString($this->getTemporarySqliteDirectory(), (string) $client->getResponse()->getContent());
    }

    public function testBackupDeletedMeanwhileSaysItNoLongerExistsAndChangesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], keepKernelBetweenRequests: true);
        $backupFilesystem = $this->useBackupStoreWithUnreadableFiles();
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $backupFilesystem->deleteWhenRead($this->getBackupFilePath($backup));
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects('/admin/backups', 303);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame(
            ["La sauvegarde n'existe plus : son fichier a été supprimé. La configuration n'a pas été modifiée."],
            $this->readFlashMessages($client->followRedirect(), 'alert'),
        );
    }

    public function testBackupRefusedByTheValidationShowsTheLocatedErrorsWithoutRestoreForm(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DAYS_REFUSED_BY_THE_VALIDATION], ConfigurationBackupReason::Manual);

        $crawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        self::assertResponseIsSuccessful();
        $this->assertSame('La sauvegarde a été refusée', $crawler->filter('[data-refused-file-errors] h2')->text());
        $this->assertSame(
            [self::DAYS_REFUSED_BY_THE_VALIDATION_ERROR],
            $crawler->filter('[data-refused-file-errors] li')->each(static fn (Crawler $errorItem): string => $errorItem->text()),
        );
        $this->assertCount(0, $crawler->filter('main form'));
        $this->assertCount(0, $crawler->filter('[data-preview-maps]'));
    }

    public function testAlteredBackupShowsItCannotBeDecryptedWithoutRestoreForm(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        file_put_contents($this->getBackupFilePath($backup), 'altered contents');

        $crawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            ['La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance.'],
            $crawler->filter('[data-refused-file-errors] li')->each(static fn (Crawler $errorItem): string => $errorItem->text()),
        );
        $this->assertCount(0, $crawler->filter('main form'));
        $this->assertStringNotContainsString($this->getTemporarySqliteDirectory(), (string) $client->getResponse()->getContent());
    }

    public function testBackupRefusedByTheValidationAtTheConfirmationGoesBackToItsPageWithTheLocatedErrors(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        file_put_contents($this->getBackupFilePath($backup), $this->encryptMaps([self::DAYS_REFUSED_BY_THE_VALIDATION]));
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups/' . $backup->id . '/restore');
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertSame(["La restauration a été refusée : la configuration n'a pas été modifiée."], $this->readFlashMessages($crawler, 'alert'));
        $this->assertSame('La sauvegarde a été refusée', $crawler->filter('[data-refused-file-errors] h2')->text());
        $this->assertSame(
            [self::DAYS_REFUSED_BY_THE_VALIDATION_ERROR],
            $crawler->filter('[data-refused-file-errors] li')->each(static fn (Crawler $errorItem): string => $errorItem->text()),
        );
        $this->assertCount(0, $crawler->filter('main form'));
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([$backup->id], $this->listBackupIds($this->getStore()));
    }

    public function testConfigurationChangedSinceThePreviewIsNotReplacedAndNotBackedUp(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $this->replaceTheStoredConfigurationWith([self::FLEET_WITH_SANDBOX_TRUCK]);
        $fingerprintAfterTheChange = $this->computeStoredConfigurationFingerprint();

        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame($fingerprintAfterTheChange, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([$backup->id], $this->listBackupIds($this->getStore()));
        $listCrawler = $client->followRedirect();
        $this->assertSame([self::CONFIGURATION_CHANGED_SINCE_THE_PREVIEW_ERROR], $this->readFlashMessages($listCrawler, 'alert'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingPreviewFingerprintKindProvider(): iterable
    {
        yield 'empty fingerprint' => ['empty'];
        yield 'absent fingerprint' => ['absent'];
    }

    #[DataProvider('missingPreviewFingerprintKindProvider')]
    public function testConfirmationWithoutThePreviewFingerprintIsRefusedLikeAChangedConfiguration(string $missingPreviewFingerprintKind): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $previewPostedValues = $confirmationCrawler->selectButton('Restaurer')->form()->getPhpValues();
        $postedValuesWithoutPreviewFingerprint = match ($missingPreviewFingerprintKind) {
            'empty' => [...$previewPostedValues, 'configurationFingerprint' => ''],
            'absent' => array_diff_key($previewPostedValues, ['configurationFingerprint' => true]),
        };
        $this->replaceTheStoredConfigurationWith([self::FLEET_WITH_SANDBOX_TRUCK]);
        $fingerprintAfterTheChange = $this->computeStoredConfigurationFingerprint();

        $client->request('POST', '/admin/backups/' . $backup->id . '/restore', $postedValuesWithoutPreviewFingerprint);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame($fingerprintAfterTheChange, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([$backup->id], $this->listBackupIds($this->getStore()));
        $listCrawler = $client->followRedirect();
        $this->assertSame([self::CONFIGURATION_CHANGED_SINCE_THE_PREVIEW_ERROR], $this->readFlashMessages($listCrawler, 'alert'));
    }

    public function testFailureWhileStoringRedirectsWithAnErrorAndKeepsTheConfiguration(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();
        $client->disableReboot();
        $this->makeEveryFlushFailWithALostConnection();

        $client->submit($confirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $listCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertSame(["La restauration a échoué : la configuration n'a pas été modifiée."], $this->readFlashMessages($listCrawler, 'alert'));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
    }

    public function testStoredObjectThatCannotBeDecryptedRefusesTheRestoreUntilTheCheckboxIsChecked(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);
        $this->alterStoredQueryParameters('Van');
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $firstConfirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $this->assertCount(1, $firstConfirmationCrawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));
        $client->submit($firstConfirmationCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups/' . $backup->id . '/restore');
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([$backup->id], $this->listBackupIds($this->getStore()));
        $confirmationCrawler = $client->followRedirect();
        $this->assertSame([self::UNREADABLE_CURRENT_CONFIGURATION_ERROR], $this->readFlashMessages($confirmationCrawler, 'alert'));
        $this->assertSame(
            'Restaurer sans sauvegarder la configuration actuelle',
            $confirmationCrawler->filter('label[for="allowRestoreWithoutPriorBackup"]')->text(),
        );
        $this->assertSame(
            [self::UNREADABLE_CURRENT_CONFIGURATION_DESCRIPTION, self::RESTORE_WITHOUT_PRIOR_BACKUP_CONSEQUENCE],
            $this->readDescriptionsOfTheRestoreWithoutPriorBackupBox($confirmationCrawler),
        );

        $restoreForm = $confirmationCrawler->selectButton('Restaurer')->form();
        $this->assertStringEndsWith('/admin/backups/' . $backup->id . '/restore', $restoreForm->getUri());
        $allowCheckbox = $restoreForm['allowRestoreWithoutPriorBackup'];
        $this->assertInstanceOf(ChoiceFormField::class, $allowCheckbox);
        $allowCheckbox->tick();
        $client->submit($restoreForm);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            [sprintf('La sauvegarde du %s a été restaurée : 1 carte.', $this->formatCreatedAt($backup))],
            $this->readFlashMessages($listCrawler, 'status'),
        );
        $this->assertSame([self::UNREADABLE_REPLACED_CONFIGURATION_WARNING], $this->readFlashMessages($listCrawler, 'alert'));
    }

    public function testRestoringAnEncryptedFileCopiedFromTheBackupsDirectory(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
                "Le fichier de sauvegarde a été restauré : 2 cartes. L'état précédent est dans la sauvegarde « Avant restauration » du %s.",
                $this->formatCreatedAt($backups[1]),
            )],
            $this->readFlashMessages($listCrawler, 'status'),
        );
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
        $this->assertSame([], $this->findPendingFilePaths());
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $this->readSessionFileContents($client));
    }

    public function testRestoringADownloadedBackupFileAfterAPreviewOfItsChanges(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $backedUpConfigurationJson = $this->getExporter()->exportAsJson();
        $listCrawler = $client->request('GET', '/admin/backups');
        $client->submit($listCrawler->selectButton('Télécharger')->form());
        self::assertResponseIsSuccessful();
        $downloadedContents = (string) $client->getResponse()->getContent();
        $this->assertSame($backedUpConfigurationJson, $downloadedContents);
        $this->getStore()->delete($backup->id);
        $this->replaceTheStoredConfigurationWith([self::DEPOT_WITHOUT_OBJECT]);
        $replacedConfigurationJson = $this->getExporter()->exportAsJson();

        $this->uploadBackupFile($client, $downloadedContents);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertSame(['depot'], $this->readPreviewMapNames($previewCrawler, 'deleted'));
        $this->assertSame(['fleet', 'delivery_van'], $this->readPreviewMapNames($previewCrawler, 'added'));
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
        $pendingFilePaths = $this->findPendingFilePaths();
        $this->assertCount(1, $pendingFilePaths);
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) file_get_contents($pendingFilePaths[0]));
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $this->readSessionFileContents($client));
        $this->assertSame($replacedConfigurationJson, $this->getExporter()->exportAsJson());

        $client->submit($previewCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($backedUpConfigurationJson, $this->getExporter()->exportAsJson());
        $backups = $this->getStore()->list();
        $this->assertSame(
            [ConfigurationBackupReason::Restore, ConfigurationBackupReason::BeforeRestore],
            array_map(static fn (ConfigurationBackup $listedBackup): ConfigurationBackupReason => $listedBackup->reason, $backups),
        );
        $this->assertSame($replacedConfigurationJson, $this->getStore()->readDecryptedContents($backups[1]->id));
        $restoredCrawler = $client->followRedirect();
        $this->assertSame(
            [sprintf(
                "Le fichier de sauvegarde a été restauré : 2 cartes. L'état précédent est dans la sauvegarde « Avant restauration » du %s.",
                $this->formatCreatedAt($backups[1]),
            )],
            $this->readFlashMessages($restoredCrawler, 'status'),
        );
        $this->assertSame([], $this->findPendingFilePaths());
    }

    public function testUploadedFileShowsThePreviewAndRestoresNothingBeforeTheConfirmation(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $this->uploadBackupFile($client, $this->encryptMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::CURRENT_API_KEY)]));

        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertResponseHasAdministrationSecurityHeaders($client);
        self::assertSelectorTextSame('h1', 'Restaurer le fichier de sauvegarde ?');
        self::assertSelectorTextContains(
            'main',
            "Toute la configuration actuelle sera remplacée par celle du fichier (2 cartes). La configuration actuelle est d'abord sauvegardée (« Avant restauration ») quand elle contient des cartes ; si elle ne peut pas l'être, la restauration est refusée.",
        );
        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Sauvegardes');
        $this->assertSame([], $this->readPreviewMapNames($previewCrawler, 'deleted'));
        $this->assertSame(['fleet'], $this->readPreviewMapNames($previewCrawler, 'added'));
        $this->assertSame(['delivery_van'], $this->readPreviewMapNames($previewCrawler, 'modified'));
        $this->assertSame(
            ['objet « Van » : paramètre « api_key » modifié'],
            $previewCrawler->filter('[data-preview-maps="modified"] [data-preview-map-changes] li')->each(static fn (Crawler $changeItem): string => $changeItem->text()),
        );
        $this->assertCount(0, $previewCrawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));
        $restoreForm = $previewCrawler->filter('main > section > form.form-stack');
        $this->assertSame('/admin/backups/restore-from-file/confirm', $restoreForm->attr('action'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}\z/', (string) $restoreForm->filter('input[type="hidden"][name="pendingConfigurationId"]')->attr('value'));
        $this->assertSame('Restaurer', $restoreForm->filter('.button-row button.danger')->text());
        $this->assertSame('restoreCancelForm', $restoreForm->filter('.button-row')->selectButton('Annuler')->attr('form'));
        $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($restoreForm);
        $pageContents = (string) $client->getResponse()->getContent();
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $pageContents);
        $this->assertStringNotContainsString(self::CURRENT_API_KEY, $pageContents);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testCancellingTheFilePreviewDiscardsTheUploadedFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->uploadBackupFile($client, $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]));
        $previewCrawler = $client->followRedirect();
        $this->assertCount(1, $this->findPendingFilePaths());

        $client->submit($previewCrawler->selectButton('Annuler')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->findPendingFilePaths());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $listCrawler = $client->followRedirect();
        $this->assertSame(["La restauration a été annulée : la configuration n'a pas changé."], $this->readFlashMessages($listCrawler, 'status'));

        $client->request('GET', self::FILE_RESTORE_PREVIEW_PATH);

        self::assertResponseRedirects('/admin/backups');
        $listCrawler = $client->followRedirect();
        $this->assertSame(['Aucune restauration en attente : déposez à nouveau le fichier.'], $this->readFlashMessages($listCrawler, 'alert'));
    }

    public function testConfigurationChangedBeforeTheFilePreviewDiscardsTheUploadedFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->uploadBackupFile($client, $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]));
        $this->replaceTheStoredConfigurationWith([self::FLEET_WITH_SANDBOX_TRUCK]);

        $client->followRedirect();

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->findPendingFilePaths());
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ['La configuration a changé depuis le dépôt du fichier : déposez à nouveau le fichier.'],
            $this->readFlashMessages($listCrawler, 'alert'),
        );
    }

    public function testConfigurationChangedSinceTheFilePreviewIsNotReplacedAndNotBackedUp(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->uploadBackupFile($client, $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]));
        $previewCrawler = $client->followRedirect();
        $this->replaceTheStoredConfigurationWith([self::FLEET_WITH_SANDBOX_TRUCK]);
        $fingerprintAfterTheChange = $this->computeStoredConfigurationFingerprint();

        $client->submit($previewCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame($fingerprintAfterTheChange, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
        $this->assertSame([], $this->findPendingFilePaths());
        $listCrawler = $client->followRedirect();
        $this->assertSame([self::FILE_CHANGED_CONFIGURATION_ERROR], $this->readFlashMessages($listCrawler, 'alert'));
    }

    public function testFileRefusedByTheValidationAtTheConfirmationIsDiscardedAndChangesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK]);
        $this->uploadBackupFile($client, $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]));
        $previewCrawler = $client->followRedirect();
        $pendingFilePaths = $this->findPendingFilePaths();
        $this->assertCount(1, $pendingFilePaths);
        file_put_contents(
            $pendingFilePaths[0],
            $this->readPendingImportFileContents(json_encode([self::DAYS_REFUSED_BY_THE_VALIDATION], JSON_THROW_ON_ERROR)),
        );

        $client->submit($previewCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertFileDoesNotExist($pendingFilePaths[0]);
        $listCrawler = $client->followRedirect();
        $this->assertSame(
            ['Le fichier en attente a été refusé : déposez-le à nouveau pour voir les erreurs.'],
            $this->readFlashMessages($listCrawler, 'alert'),
        );
        $this->assertSame(['fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testFileUploadedSinceThePreviewIsNotRestoredFromTheOlderPreview(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->uploadBackupFile($client, $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]));
        $olderPreviewCrawler = $client->followRedirect();
        $this->uploadBackupFile($client, $this->encryptMaps([self::FLEET_WITH_SANDBOX_TRUCK]));

        $client->submit($olderPreviewCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(1, $this->findPendingFilePaths());
        $previewCrawler = $client->followRedirect();
        $this->assertSame(['Un autre fichier a été déposé depuis cet aperçu : vérifiez le nouvel aperçu.'], $this->readFlashMessages($previewCrawler, 'alert'));
        $this->assertSame(['fleet'], $this->readPreviewMapNames($previewCrawler, 'added'));
    }

    public function testFileRestoreConfirmationWithAnExpiredFormGoesBackToThePreviewWithoutTheBoxWhenTheDataIsReadable(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->uploadBackupFile($client, $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]));
        $previewCrawler = $client->followRedirect();
        $pendingRestoreId = (string) $previewCrawler->filter('input[name="pendingConfigurationId"]')->attr('value');

        $client->request('POST', '/admin/backups/restore-from-file/confirm', [
            '_token' => 'forged',
            'pendingConfigurationId' => $pendingRestoreId,
        ]);

        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(1, $this->findPendingFilePaths());
        $previewCrawler = $client->followRedirect();
        $this->assertSame([ExpiredFormMessage::TEXT], $this->readFlashMessages($previewCrawler, 'alert'));
        $this->assertCount(0, $previewCrawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));
    }

    public function testAPendingImportAndAPendingFileRestoreAreKeptApart(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $configurationCrawler = $client->request('GET', '/admin/configuration');
        $importForm = $configurationCrawler->selectButton("Voir l'aperçu")->form();
        $configurationFileField = $importForm['configuration_import[configurationFile]'];
        $this->assertInstanceOf(FileFormField::class, $configurationFileField);
        $configurationFileField->upload($this->writeUploadedFile(json_encode([self::DEPOT_WITHOUT_OBJECT], JSON_THROW_ON_ERROR)));
        $client->submit($importForm);
        self::assertResponseRedirects('/admin/configuration/import/preview');

        $this->uploadBackupFile($client, $this->encryptMaps([self::FLEET_WITH_SANDBOX_TRUCK]));

        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $this->assertCount(2, $this->findPendingFilePaths());
        $importPreviewCrawler = $client->request('GET', '/admin/configuration/import/preview');
        self::assertResponseIsSuccessful();
        $this->assertSame(['depot'], $this->readPreviewMapNames($importPreviewCrawler, 'added'));
        $restorePreviewCrawler = $client->request('GET', self::FILE_RESTORE_PREVIEW_PATH);
        self::assertResponseIsSuccessful();
        $this->assertSame(['fleet'], $this->readPreviewMapNames($restorePreviewCrawler, 'added'));

        $importTokenOfTheOtherFile = $importPreviewCrawler->selectButton('Remplacer la configuration')->form()->getPhpValues()['_token'];
        $client->submit($restorePreviewCrawler->selectButton('Restaurer')->form(['_token' => $importTokenOfTheOtherFile]));

        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $this->assertSame([ExpiredFormMessage::TEXT], $this->readFlashMessages($client->followRedirect(), 'alert'));
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(2, $this->findPendingFilePaths());
    }

    public function testRestoringABackupFetchedFromABackupDestinationAfterTheLossOfTheLocalOnes(): void
    {
        $this->prepareAdministrationDatabaseWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        foreach ($this->listBackupIds($this->getStore()) as $localBackupId) {
            $this->getStore()->delete($localBackupId);
        }
        $this->replaceTheStoredConfigurationWith([self::DEPOT_WITHOUT_OBJECT]);

        $this->submitRestoreFromFile($client, $fetchedBackupContents);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($backedUpConfigurationJson, $this->getExporter()->exportAsJson());
        $restoredCrawler = $client->followRedirect();
        $this->assertStringStartsWith('Le fichier de sauvegarde a été restauré : 2 cartes.', $this->readFlashMessages($restoredCrawler, 'status')[0] ?? '');
    }

    public function testRestoringTheAttachmentOfABackupEmailAfterTheLossOfTheLocalBackups(): void
    {
        $this->prepareAdministrationDatabaseWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        foreach ($this->listBackupIds($this->getStore()) as $localBackupId) {
            $this->getStore()->delete($localBackupId);
        }
        $this->replaceTheStoredConfigurationWith([self::DEPOT_WITHOUT_OBJECT]);

        $this->submitRestoreFromFile($client, $attachedBackupContents);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame($backedUpConfigurationJson, $this->getExporter()->exportAsJson());
        $restoredCrawler = $client->followRedirect();
        $this->assertStringStartsWith('Le fichier de sauvegarde a été restauré : 2 cartes.', $this->readFlashMessages($restoredCrawler, 'status')[0] ?? '');
    }

    public function testFileRestoreWithoutAFileIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $crawler = $client->request('GET', '/admin/backups');
        $uploadForm = $crawler->selectButton(self::RESTORE_FROM_FILE_BUTTON_LABEL)->form();

        $crawler = $client->submit($uploadForm);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Choisissez un fichier de sauvegarde.', $crawler->filter('main')->text());
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($crawler, 'Non restauré', 1);
        $this->assertSame('#configuration_backup_restore_backupFile', $crawler->filter('[data-form-error-summary] a')->attr('href'));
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
    }

    #[DataProvider('undecryptableFileKindProvider')]
    public function testFileThatCannotBeDecryptedIsRefusedAndChangesNothing(string $undecryptableFileKind): void
    {
        $this->prepareAdministrationDatabaseWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $encryptedWithAnotherKey = 'another key' === $undecryptableFileKind ? $this->encryptWithAnotherKey('[{"mapName":"depot"}]') : '';
        $client = $this->createLoggedInAdministrationClient();
        $uploadedContents = match ($undecryptableFileKind) {
            'altered backup' => $this->alterLastByte($this->encryptMaps([self::DEPOT_WITHOUT_OBJECT])),
            'another key' => $encryptedWithAnotherKey,
            'pending import' => $this->readPendingImportFileContents('[{"mapName":"depot"}]'),
        };
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $crawler = $this->uploadBackupFile($client, $uploadedContents);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([self::UNDECRYPTABLE_FILE_ERROR], $crawler->filter('#configuration_backup_restore_backupFile_error1')->each(
            static fn (Crawler $errorItem): string => $errorItem->text(),
        ));
        $this->assertSame('true', $crawler->filter('#configuration_backup_restore_backupFile')->attr('aria-invalid'));
        $this->assertCount(1, $crawler->filter('main [role="alert"]'));
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($crawler, 'Non restauré', 1);
        $this->assertSame('#configuration_backup_restore_backupFile', $crawler->filter('[data-form-error-summary] a')->attr('href'));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    /**
     * The second value is a regular expression: the line and column of a JSON syntax error are shown only when the PHP version gives them.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function plainFileRefusedByTheImporterProvider(): iterable
    {
        yield 'downloaded file saved again with a byte order mark' => [
            "\u{FEFF}" . json_encode([self::DEPOT_WITHOUT_OBJECT], JSON_THROW_ON_ERROR),
            '/^' . preg_quote("fichier : Le fichier doit être encodé en UTF-8 sans marque d'ordre des octets (BOM) : enregistrez-le de nouveau en UTF-8.", '/') . '$/u',
        ];
        yield 'truncated downloaded file' => [
            '[{"mapName":"depot"',
            '/^' . preg_quote("fichier\u{202F}: Le fichier n'est pas un JSON valide\u{202F}: erreur de syntaxe", '/') . '( à la ligne \d+, colonne \d+)?\.$/u',
        ];
    }

    #[DataProvider('plainFileRefusedByTheImporterProvider')]
    public function testPlainFileRefusedByTheImporterShowsItsPreciseError(string $uploadedContents, string $expectedErrorPattern): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $crawler = $this->uploadBackupFile($client, $uploadedContents);

        self::assertResponseStatusCodeSame(422);
        $refusedFileErrors = $crawler->filter('#configuration_backup_restore_backupFile_error1')->each(
            static fn (Crawler $errorItem): string => $errorItem->text(),
        );
        $this->assertCount(1, $refusedFileErrors);
        $this->assertMatchesRegularExpression($expectedErrorPattern, $refusedFileErrors[0]);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->findPendingFilePaths());
    }

    public function testEmptyFileIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $crawler = $this->uploadBackupFile($client, '');

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Le fichier est vide.', $crawler->filter('main')->text());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testFileRefusedByTheValidationAnswers422WithTheLocatedErrors(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $crawler = $this->uploadBackupFile($client, $this->getFileEncrypter()->encryptContents('[]'));

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(['fichier : Le fichier ne contient aucune carte.'], $crawler->filter('#configuration_backup_restore_backupFile_error1')->each(
            static fn (Crawler $errorItem): string => $errorItem->text(),
        ));
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testFileRestoreIsRefusedWhenTheBeforeRestoreBackupCannotBeWritten(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $encryptedContents = $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]);
        touch($this->getTemporarySqliteDirectory() . '/backups');
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $this->submitRestoreFromFile($client, $encryptedContents);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(1, $this->findPendingFilePaths());
        $previewCrawler = $client->followRedirect();
        $this->assertSame(
            ["La restauration a été refusée : la sauvegarde « Avant restauration » n'a pas pu être écrite. La configuration n'a pas été modifiée."],
            $this->readFlashMessages($previewCrawler, 'alert'),
        );

        unlink($this->getTemporarySqliteDirectory() . '/backups');
        $client->submit($previewCrawler->selectButton('Restaurer')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->findPendingFilePaths());
    }

    public function testFileRestoreWithAnObjectThatCannotBeDecryptedIsRefusedUntilTheCheckboxIsChecked(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $encryptedContents = $this->encryptMaps([self::DEPOT_WITHOUT_OBJECT]);
        $this->alterStoredQueryParameters('Van');
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $this->uploadBackupFile($client, $encryptedContents);
        $firstPreviewCrawler = $client->followRedirect();
        $this->assertCount(1, $firstPreviewCrawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));
        $client->submit($firstPreviewCrawler->selectButton('Restaurer')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
        $this->assertCount(1, $this->findPendingFilePaths());
        $previewCrawler = $client->followRedirect();
        $this->assertSame([self::UNREADABLE_CURRENT_CONFIGURATION_ERROR], $this->readFlashMessages($previewCrawler, 'alert'));
        $this->assertSame(
            [self::UNREADABLE_CURRENT_CONFIGURATION_DESCRIPTION, self::RESTORE_WITHOUT_PRIOR_BACKUP_CONSEQUENCE],
            $this->readDescriptionsOfTheRestoreWithoutPriorBackupBox($previewCrawler),
        );

        $restoreForm = $previewCrawler->selectButton('Restaurer')->form();
        $this->assertStringEndsWith('/admin/backups/restore-from-file/confirm', $restoreForm->getUri());
        $allowCheckbox = $restoreForm['allowRestoreWithoutPriorBackup'];
        $this->assertInstanceOf(ChoiceFormField::class, $allowCheckbox);
        $allowCheckbox->tick();
        $client->submit($restoreForm);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->findPendingFilePaths());
        $this->assertSame(['depot'], $this->fetchStoredMapNamesOrderedBy('id'));
        $listCrawler = $client->followRedirect();
        $this->assertSame(['Le fichier de sauvegarde a été restauré : 1 carte.'], $this->readFlashMessages($listCrawler, 'status'));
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
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        $this->assertCount(2, $this->listBackupIds($this->getStore()));
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', ExpiredFormMessage::TEXT);
    }

    public function testExpiredFormGoesBackToTheRestorePageThatOffersTheBoxOnlyForUnreadableData(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);

        $client->request('POST', '/admin/backups/' . $backup->id . '/restore', ['_token' => 'forged']);

        self::assertResponseRedirects('/admin/backups/' . $backup->id . '/restore');
        $readableConfirmationCrawler = $client->followRedirect();
        $this->assertCount(0, $readableConfirmationCrawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));

        $this->alterStoredQueryParameters('Van');
        $unreadableConfirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');
        $this->assertCount(1, $unreadableConfirmationCrawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testForgedOfferParameterShowsNoBoxWhenEveryStoredObjectIsReadable(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::DEPOT_WITHOUT_OBJECT], ConfigurationBackupReason::Manual);

        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore?offerRestoreWithoutPriorBackup=1');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $confirmationCrawler->filter('input[name="allowRestoreWithoutPriorBackup"]'));
    }

    public function testUnreadableObjectOfAMapTheBackupDeletesIsNamedBesideTheBoxAtTheFirstView(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfMaps([self::FLEET_WITH_SANDBOX_TRUCK], ConfigurationBackupReason::Manual);
        $this->alterStoredQueryParameters('Van');

        $confirmationCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/restore');

        self::assertResponseIsSuccessful();
        $this->assertSame(['delivery_van'], $this->readPreviewMapNames($confirmationCrawler, 'deleted'));
        $this->assertSame(
            [self::UNREADABLE_CURRENT_CONFIGURATION_DESCRIPTION, self::RESTORE_WITHOUT_PRIOR_BACKUP_CONSEQUENCE],
            $this->readDescriptionsOfTheRestoreWithoutPriorBackupBox($confirmationCrawler),
        );
    }

    public function testUnreadableObjectOfAMapTheUploadedFileDeletesIsNamedBesideTheBoxAtTheFirstView(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_SANDBOX_TRUCK, $this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $encryptedContents = $this->encryptMaps([self::FLEET_WITH_SANDBOX_TRUCK]);
        $this->alterStoredQueryParameters('Van');

        $this->uploadBackupFile($client, $encryptedContents);
        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();

        self::assertResponseIsSuccessful();
        $this->assertSame(['delivery_van'], $this->readPreviewMapNames($previewCrawler, 'deleted'));
        $this->assertSame(
            [self::UNREADABLE_CURRENT_CONFIGURATION_DESCRIPTION, self::RESTORE_WITHOUT_PRIOR_BACKUP_CONSEQUENCE],
            $this->readDescriptionsOfTheRestoreWithoutPriorBackupBox($previewCrawler),
        );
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
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $uploadedFile = new UploadedFile($this->writeUploadedFile($this->encryptMaps([self::DEPOT_WITHOUT_OBJECT])), 'backup.json.enc', 'application/octet-stream', null, true);

        $crawler = $client->request(
            'POST',
            '/admin/backups/restore-from-file',
            ['configuration_backup_restore' => $postedTokenParameters],
            ['configuration_backup_restore' => ['backupFile' => $uploadedFile]],
        );

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(ExpiredFormMessage::TEXT, $crawler->filter('main')->text());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds($this->getStore()));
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
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $client->request($httpMethod, $path);

        self::assertResponseStatusCodeSame(404);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertCount(1, $this->listBackupIds($this->getStore()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function protectedRequestProvider(): iterable
    {
        yield 'GET restore' => ['GET', '/admin/backups/' . self::EXISTING_BACKUP_ID_WITHOUT_FILE . '/restore'];
        yield 'POST restore' => ['POST', '/admin/backups/' . self::EXISTING_BACKUP_ID_WITHOUT_FILE . '/restore'];
        yield 'POST restore from file' => ['POST', '/admin/backups/restore-from-file'];
        yield 'GET file restore preview' => ['GET', self::FILE_RESTORE_PREVIEW_PATH];
        yield 'POST file restore confirmation' => ['POST', '/admin/backups/restore-from-file/confirm'];
        yield 'POST file restore cancellation' => ['POST', '/admin/backups/restore-from-file/cancel'];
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

    private function uploadBackupFile(KernelBrowser $client, string $uploadedContents): Crawler
    {
        $crawler = $client->request('GET', '/admin/backups');
        $uploadForm = $crawler->selectButton(self::RESTORE_FROM_FILE_BUTTON_LABEL)->form();

        $backupFileField = $uploadForm['configuration_backup_restore[backupFile]'];
        $this->assertInstanceOf(FileFormField::class, $backupFileField);
        $backupFileField->upload($this->writeUploadedFile($uploadedContents));

        return $client->submit($uploadForm);
    }

    private function submitRestoreFromFile(KernelBrowser $client, string $uploadedContents): Crawler
    {
        $this->uploadBackupFile($client, $uploadedContents);
        self::assertResponseRedirects(self::FILE_RESTORE_PREVIEW_PATH);
        $previewCrawler = $client->followRedirect();

        return $client->submit($previewCrawler->selectButton('Restaurer')->form());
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
    private function readPreviewMapNames(Crawler $crawler, string $previewCategory): array
    {
        return $crawler->filter(sprintf('[data-preview-maps="%s"] > li > [data-preview-map-name]', $previewCategory))->each(
            static fn (Crawler $mapName): string => $mapName->text(),
        );
    }

    /**
     * @return list<string>
     */
    private function readDescriptionsOfTheRestoreWithoutPriorBackupBox(Crawler $crawler): array
    {
        $describingElementIds = explode(' ', (string) $crawler->filter('#allowRestoreWithoutPriorBackup')->attr('aria-describedby'));

        return array_map(
            static fn (string $describingElementId): string => $crawler->filter('#' . $describingElementId)->text(),
            $describingElementIds,
        );
    }

    /**
     * @return list<string>
     */
    private function readPreviewWarnings(Crawler $crawler): array
    {
        return $crawler->filter('[data-import-warnings] li')->each(static fn (Crawler $warningItem): string => $warningItem->text());
    }

    private function fetchStoredRefreshIntervalOfMap(string $mapName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT refresh_interval FROM map_definition WHERE name = ?', [$mapName]);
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

        return (string) file_get_contents($this->getTemporarySqliteDirectory() . '/pending-imports/' . $pendingImportId . '.json.enc');
    }

    /**
     * @return list<string>
     */
    private function findPendingFilePaths(): array
    {
        return glob($this->getTemporarySqliteDirectory() . '/pending-imports/*') ?: [];
    }

    private function alterLastByte(string $contents): string
    {
        return substr($contents, 0, -1) . chr(ord($contents[-1]) ^ 0x01);
    }

    private function writeUploadedFile(string $fileContents): string
    {
        $uploadDirectory = $this->getTemporarySqliteDirectory() . '/uploads';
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

    private function formatCreatedAt(ConfigurationBackup $backup): string
    {
        return $backup->formatCreatedAt((new DateTimeImmutable())->getTimezone());
    }

    private function getBackupFilePath(ConfigurationBackup $backup): string
    {
        return $this->getTemporarySqliteDirectory() . '/backups/' . $backup->id . '.json.enc';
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
}
