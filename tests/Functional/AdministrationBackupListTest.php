<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Service\ScheduledConfigurationBackupRun;
use App\Service\ScheduledConfigurationBackupRunStore;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\User\InMemoryUser;

class AdministrationBackupListTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use ClockSensitiveTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-4b9c2e';

    private const string EXPIRED_FORM_SUFFIX = ' : le formulaire a expiré. Recommencez.';

    private const string EXISTING_BACKUP_ID_WITHOUT_FILE = '20261206T090000.000000Z-manual-1maps';

    private string $geolocDataDirectory = '';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testListShowsEachBackupNewestFirstWithoutAnySecret(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()], '12');
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $modificationBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);
        static::mockTime(new DateTimeImmutable('2026-12-06 11:30:00'));
        $manualBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        self::assertResponseHasAdministrationSecurityHeaders($client);
        self::assertSelectorTextSame('h1', 'Sauvegardes');
        self::assertSelectorTextContains(
            'main',
            'Une sauvegarde chiffrée est créée après chaque modification de la configuration. Les 12 plus récentes sont conservées.',
        );
        self::assertSelectorTextSame(
            'p[role="note"]',
            "Le fichier téléchargé contient les secrets en clair (clés d'API, jetons) : conservez-le en lieu sûr et supprimez-le après usage.",
        );
        $this->assertSame(['Date', 'Motif', 'Cartes', 'Taille', 'Actions'], $crawler->filter('thead th')->each(
            static fn (Crawler $headerCell): string => $headerCell->text(),
        ));
        $this->assertSame(
            [
                ['06/12/2026 11:30:00', 'Manuel', '1', $this->formatSizeInKilobytes($manualBackup)],
                ['06/12/2026 10:00:00', 'Modification', '1', $this->formatSizeInKilobytes($modificationBackup)],
            ],
            $crawler->filter('tbody tr')->each(static fn (Crawler $row): array => [
                $row->filter('th')->text(),
                $row->filter('td')->eq(0)->text(),
                $row->filter('td')->eq(1)->text(),
                $row->filter('td')->eq(2)->text(),
            ]),
        );
        $this->assertSame('false', $crawler->filter('form[action="/admin/backups/' . $manualBackup->id . '/download"]')->attr('data-turbo'));
        $this->assertSame(
            '/admin/backups/' . $manualBackup->id . '/delete',
            $crawler->filter('tbody tr')->first()->selectLink('Supprimer')->attr('href'),
        );
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
    }

    public function testListWithoutAnyBackupShowsTheEmptyStateAndTheCreateButton(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', "Aucune sauvegarde pour l'instant.");
        self::assertSelectorTextContains('main', 'Les 30 plus récentes sont conservées.');
        $this->assertCount(0, $crawler->filter('table'));
        $this->assertCount(1, $crawler->selectButton('Créer une sauvegarde'));
    }

    public function testListWithoutScheduledRunShowsTheScheduledExecutionAsNotConfigured(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(['Exécution planifiée : non configurée.'], $this->readScheduledBackupRunLines($crawler));
    }

    /**
     * @return iterable<string, array{ConfigurationBackupRecordingStatus, string}>
     */
    public static function lastScheduledRunResultProvider(): iterable
    {
        yield 'identical configuration' => [
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            'Dernière exécution planifiée : 07/12/2026 03:00:00, configuration identique à la dernière sauvegarde, aucun fichier créé.',
        ];
        yield 'failure' => [
            ConfigurationBackupRecordingStatus::Failed,
            "Dernière exécution planifiée : 07/12/2026 03:00:00, échec, l'erreur est journalisée.",
        ];
    }

    #[DataProvider('lastScheduledRunResultProvider')]
    public function testListShowsTheDateAndResultOfTheLastScheduledRun(ConfigurationBackupRecordingStatus $status, string $expectedLine): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', $status, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame([$expectedLine], $this->readScheduledBackupRunLines($crawler));
        $this->assertCount(0, $crawler->filter('[data-scheduled-backup-run].warning'));
    }

    public function testListShowsTheFirstExpectedRunWhenTheSchedulerStartedButHasNotRunYet(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->saveScheduledBackupRun(null, null, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame(
            ['Exécution planifiée : configurée, première exécution prévue le 08/12/2026 03:00:00.'],
            $this->readScheduledBackupRunLines($crawler),
        );
    }

    public function testListWarnsWhenTheExpectedRunIsOverdueAndKeepsTheLastRun(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-08 05:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame(
            [
                'Exécution planifiée en retard : elle était prévue le 08/12/2026 03:00:00. Vérifiez le service scheduler (docker compose logs scheduler).',
                'Dernière exécution planifiée : 07/12/2026 03:00:00, sauvegarde créée.',
            ],
            $this->readScheduledBackupRunLines($crawler),
        );
        $this->assertCount(1, $crawler->filter('p.warning[data-scheduled-backup-run]'));
    }

    public function testListWarnsWhenTheFirstExpectedRunIsOverdue(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->saveScheduledBackupRun(null, null, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-08 05:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame(
            ['Exécution planifiée en retard : elle était prévue le 08/12/2026 03:00:00. Vérifiez le service scheduler (docker compose logs scheduler).'],
            $this->readScheduledBackupRunLines($crawler),
        );
    }

    public function testRefusedFileRestoreShowsTheLastScheduledRunToo(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));
        $crawler = $client->request('GET', '/admin/backups');

        $refusedCrawler = $client->submit($crawler->selectButton('Restaurer depuis le fichier')->form());

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            ['Dernière exécution planifiée : 07/12/2026 03:00:00, sauvegarde créée.'],
            $this->readScheduledBackupRunLines($refusedCrawler),
        );
    }

    public function testNavigationLinksToThePageAndMarksItAsTheCurrentPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $crawler = $client->request('GET', '/admin');
        $this->assertSame('/admin/backups', $crawler->filter('nav[aria-label="Administration"]')->selectLink('Sauvegardes')->attr('href'));

        $client->request('GET', '/admin/backups');
        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Sauvegardes');

        $client->request('GET', '/admin/backups/' . $backup->id . '/delete');
        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Sauvegardes');
    }

    public function testCreatingWritesOneManualBackupAndCreatingAgainWritesNone(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);

        $crawler = $client->request('GET', '/admin/backups');
        $client->submit($crawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertMatchesRegularExpression('/^20261206T090000\.\d{6}Z-manual-1maps\.json\.enc$/', $backupFileNames[0]);
        $listCrawler = $client->followRedirect();
        $this->assertSame('Sauvegarde créée : 06/12/2026 10:00:00.', $listCrawler->filter('p[role="status"]')->text());
        $this->assertCount(1, $listCrawler->filter('tbody tr'));

        static::mockTime(new DateTimeImmutable('2026-12-06 10:05:00'));
        $client->submit($listCrawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertSame($backupFileNames, $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="status"]',
            'La configuration est identique à la sauvegarde du 06/12/2026 10:00:00 : aucun fichier créé.',
        );
    }

    public function testCreatingWithoutAnyMapWritesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/backups');
        $client->submit($crawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="status"]', 'La configuration ne contient aucune carte : aucun fichier créé.');
    }

    public function testCreatingIsRefusedWhenAnObjectCannotBeDecrypted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->alterStoredQueryParameters('Van');

        $crawler = $client->request('GET', '/admin/backups');
        $client->submit($crawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="alert"]',
            'La sauvegarde a été refusée : des objets ne peuvent pas être déchiffrés. Objets concernés : carte « delivery_van », objet « Van ».',
        );
    }

    public function testDownloadAnswersTheDecryptedConfigurationAsAJsonFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $exportedJson = $this->getExporter()->exportAsJson();

        $crawler = $client->request('GET', '/admin/backups');
        $client->submit($crawler->filter('form[action="/admin/backups/' . $backup->id . '/download"]')->form());

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename=geoloc-map-backup-' . $backup->id . '.json');
        self::assertResponseHasAdministrationSecurityHeaders($client);
        $this->assertSame($exportedJson, $client->getResponse()->getContent());
        $this->assertStringContainsString(self::SECRET_API_KEY, $exportedJson);
    }

    public function testDownloadOfAnAlteredBackupIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $crawler = $client->request('GET', '/admin/backups');
        file_put_contents($this->getBackupFilePath($backup), 'altered contents');

        $client->submit($crawler->filter('form[action="/admin/backups/' . $backup->id . '/download"]')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="alert"]',
            'La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance.',
        );
        $this->assertStringNotContainsString($this->geolocDataDirectory, (string) $client->getResponse()->getContent());
    }

    public function testDeleteConfirmationPageDeletesNothing(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);

        $crawler = $client->request('GET', '/admin/backups/' . $backup->id . '/delete');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Supprimer la sauvegarde du 06/12/2026 10:00:00 ?');
        $this->assertSame('Supprimer définitivement', $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin/backups', $crawler->selectLink('Annuler')->attr('href'));
        $this->assertCount(1, $this->findBackupFileNames());
    }

    public function testDeletionRemovesOnlyThatBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $deletedBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);
        static::mockTime(new DateTimeImmutable('2026-12-06 11:00:00'));
        $keptBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $crawler = $client->request('GET', '/admin/backups/' . $deletedBackup->id . '/delete');
        $client->submit($crawler->selectButton('Supprimer définitivement')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([$keptBackup->id . '.json.enc'], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="status"]', 'La sauvegarde du 06/12/2026 10:00:00 a été supprimée.');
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
    public function testCreateWithoutAValidTokenIsRefused(string $refusedTokenKind): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $existingBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);
        $this->alterTheStoredConfiguration();

        $client->request('POST', '/admin/backups/create', $this->buildRefusedTokenParameters($client, $refusedTokenKind, $existingBackup));

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([$existingBackup->id . '.json.enc'], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', 'La sauvegarde a été refusée' . self::EXPIRED_FORM_SUFFIX);
    }

    #[DataProvider('refusedTokenKindProvider')]
    public function testDownloadWithoutAValidTokenIsRefused(string $refusedTokenKind): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $otherBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);
        $downloadedBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $client->request(
            'POST',
            '/admin/backups/' . $downloadedBackup->id . '/download',
            $this->buildRefusedTokenParameters($client, $refusedTokenKind, $otherBackup),
        );

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', 'Le téléchargement a été refusé' . self::EXPIRED_FORM_SUFFIX);
    }

    #[DataProvider('refusedTokenKindProvider')]
    public function testDeletionWithoutAValidTokenIsRefused(string $refusedTokenKind): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $otherBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);
        $targetedBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $client->request(
            'POST',
            '/admin/backups/' . $targetedBackup->id . '/delete',
            $this->buildRefusedTokenParameters($client, $refusedTokenKind, $otherBackup),
        );

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups/' . $targetedBackup->id . '/delete');
        $this->assertCount(2, $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', 'La suppression a été refusée' . self::EXPIRED_FORM_SUFFIX);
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
            'date that does not exist' => '20261306T090000.000000Z-manual-1maps',
            'well-formed id without file' => self::EXISTING_BACKUP_ID_WITHOUT_FILE,
        ];

        foreach ($forgedBackupIds as $forgedBackupIdLabel => $forgedBackupId) {
            yield 'GET delete, ' . $forgedBackupIdLabel => ['GET', '/admin/backups/' . $forgedBackupId . '/delete'];
            yield 'POST delete, ' . $forgedBackupIdLabel => ['POST', '/admin/backups/' . $forgedBackupId . '/delete'];
            yield 'POST download, ' . $forgedBackupIdLabel => ['POST', '/admin/backups/' . $forgedBackupId . '/download'];
        }
    }

    #[DataProvider('forgedBackupRequestProvider')]
    public function testForgedBackupIdAnswersNotFound(string $httpMethod, string $path): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);

        $client->request($httpMethod, $path);

        self::assertResponseStatusCodeSame(404);
        $this->assertCount(1, $this->findBackupFileNames());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function protectedRequestProvider(): iterable
    {
        yield 'GET list' => ['GET', '/admin/backups'];
        yield 'POST create' => ['POST', '/admin/backups/create'];
        yield 'POST download' => ['POST', '/admin/backups/' . self::EXISTING_BACKUP_ID_WITHOUT_FILE . '/download'];
        yield 'GET delete' => ['GET', '/admin/backups/' . self::EXISTING_BACKUP_ID_WITHOUT_FILE . '/delete'];
        yield 'POST delete' => ['POST', '/admin/backups/' . self::EXISTING_BACKUP_ID_WITHOUT_FILE . '/delete'];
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

    /**
     * @return array<string, string>
     */
    private function buildRefusedTokenParameters(KernelBrowser $client, string $refusedTokenKind, ConfigurationBackup $otherBackup): array
    {
        return match ($refusedTokenKind) {
            'none' => [],
            'forged' => ['_token' => 'forged'],
            'another backup' => ['_token' => $this->readDeleteTokenOfBackup($client, $otherBackup)],
        };
    }

    private function readDeleteTokenOfBackup(KernelBrowser $client, ConfigurationBackup $backup): string
    {
        $deleteCrawler = $client->request('GET', '/admin/backups/' . $backup->id . '/delete');

        return (string) $deleteCrawler->filter('input[name="_token"]')->attr('value');
    }

    private function writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason $reason): ConfigurationBackup
    {
        $plainConfigurationJson = $this->getExporter()->exportAsJson();
        /** @var list<mixed> $exportedMapConfigurations */
        $exportedMapConfigurations = json_decode($plainConfigurationJson, true, flags: JSON_THROW_ON_ERROR);
        $store = $this->getStore();

        return $store->runExclusively(
            static fn (): ConfigurationBackup => $store->write($plainConfigurationJson, $reason, count($exportedMapConfigurations)),
        );
    }

    private function saveScheduledBackupRun(?string $ranAt, ?ConfigurationBackupRecordingStatus $status, string $nextRunAt): void
    {
        $runStore = static::getContainer()->get(ScheduledConfigurationBackupRunStore::class);
        $this->assertInstanceOf(ScheduledConfigurationBackupRunStore::class, $runStore);

        $ranAtDate = null === $ranAt ? null : new DateTimeImmutable($ranAt);
        $runStore->save(new ScheduledConfigurationBackupRun($ranAtDate, $status, new DateTimeImmutable($nextRunAt)));
    }

    /**
     * @return list<string>
     */
    private function readScheduledBackupRunLines(Crawler $crawler): array
    {
        return $crawler->filter('[data-scheduled-backup-run]')->each(static fn (Crawler $line): string => $line->text());
    }

    private function alterTheStoredConfiguration(): void
    {
        $this->getDatabaseConnection()->executeStatement('UPDATE map_definition SET default_zoom_level = 15');
    }

    private function formatSizeInKilobytes(ConfigurationBackup $backup): string
    {
        return number_format($backup->sizeInBytes / 1024, 1, ',', ' ') . ' Ko';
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

    private function getBackupFilePath(ConfigurationBackup $backup): string
    {
        return $this->geolocDataDirectory . '/backups/' . $backup->id . '.json.enc';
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
    private function createLoggedInAdministrationClientWithMaps(array $pivotMapConfigurations, ?string $backupRetentionCount = null): KernelBrowser
    {
        $this->geolocDataDirectory = $this->useTemporarySqliteDatabase('database');
        if (null !== $backupRetentionCount) {
            $this->replaceBackupRetentionCountEnvironmentValue($backupRetentionCount);
        }
        $adminPasswordHash = self::hashAdminPassword();
        $this->replaceAdminPasswordHashEnvironmentValue($adminPasswordHash);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations($pivotMapConfigurations);
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser(new InMemoryUser('admin', $adminPasswordHash, ['ROLE_ADMIN']), 'admin');

        return $client;
    }
}
