<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\BackupDestinationFailure;
use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Form\ExpiredFormMessage;
use App\Model\BackupDestinationStatus;
use App\Model\ConfigurationBackup;
use App\Model\EmailRecipientDeliveryStatus;
use App\Model\ScheduledConfigurationBackupRun;
use App\Service\BackupDestinationStatusStore;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Service\ScheduledConfigurationBackupRunStore;
use App\Tests\Support\AdministrationPageAssertionsTrait;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\BackupStoreWithUnreadableFilesTrait;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Tests\Support\UtcDateTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

class AdministrationBackupListTest extends WebTestCase
{
    use AdministrationPageAssertionsTrait;
    use AdministrationSecurityHeadersAssertionsTrait;
    use BackupsDirectoryLockHolderTrait;
    use BackupStoreWithUnreadableFilesTrait;
    use ClockSensitiveTrait;
    use DeliveryVanMapTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;
    use UtcDateTrait;

    private const string SECRET_API_KEY = 'secret-api-key-4b9c2e';

    private const string EXISTING_BACKUP_ID_WITHOUT_FILE = '20261206T090000.000000Z-manual-1maps';

    private const string SFTP_USER_NAME = 'sftp-operator-3c81';
    private const string SFTP_PASSWORD = 'Sftp-Password-List-9a4f';
    private const string SFTP_PRIVATE_KEY_PATH = '/run/secrets/sftp-key-list-6d2e';
    private const string SFTP_PRIVATE_KEY_PASSPHRASE = 'Key-Passphrase-List-0b7c';
    private const string S3_ACCESS_KEY_ID = 'AKIALISTPAGETEST';
    private const string S3_SECRET_ACCESS_KEY = 'S3-Secret-List-8e5d';

    private const string SFTP_PASSWORD_DESTINATION_DSN = 'sftp://' . self::SFTP_USER_NAME . ':' . self::SFTP_PASSWORD . '@backup.example.com/srv/geoloc';
    private const string SFTP_PRIVATE_KEY_DESTINATION_DSN = 'sftp://' . self::SFTP_USER_NAME . '@archive.example.com:2222/var/backups/geoloc?private_key=' . self::SFTP_PRIVATE_KEY_PATH . '&passphrase=' . self::SFTP_PRIVATE_KEY_PASSPHRASE;
    private const string AWS_S3_DESTINATION_DSN = 's3://' . self::S3_ACCESS_KEY_ID . ':' . self::S3_SECRET_ACCESS_KEY . '@geoloc-backups/production?region=eu-west-3';
    private const string S3_COMPATIBLE_DESTINATION_DSN = 's3://' . self::S3_ACCESS_KEY_ID . ':' . self::S3_SECRET_ACCESS_KEY . '@geoloc?endpoint=https://storage.example.com:9000';

    private const string SFTP_PASSWORD_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';
    private const string SFTP_PRIVATE_KEY_DESTINATION = 'sftp://archive.example.com:2222/var/backups/geoloc';
    private const string AWS_S3_DESTINATION = 's3://s3.eu-west-3.amazonaws.com/geoloc-backups/production';
    private const string S3_COMPATIBLE_DESTINATION = 's3://storage.example.com:9000/geoloc';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testListShowsEachBackupNewestFirstWithoutAnySecret(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], '12');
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
            "Le fichier téléchargé contient les secrets en clair (clés d'API, jetons) : conservez-le en lieu sûr et supprimez-le après usage. Il se restaure avec « Restaurer depuis un fichier », en bas de cette page.",
        );
        $this->assertSame(['Date', 'Motif', 'Cartes', 'Taille', 'Actions'], $crawler->filter('thead th')->each(
            static fn (Crawler $headerCell): string => $headerCell->text(),
        ));
        $this->assertSame(
            [
                ['06/12/2026 11:30:00', 'Manuel', 'Cartes : 1', $this->formatSizeInKilobytes($manualBackup)],
                ['06/12/2026 10:00:00', 'Modification', 'Cartes : 1', $this->formatSizeInKilobytes($modificationBackup)],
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

    public function testRestoreFromFileAsksOnlyForTheFileThenShowsAPreview(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(
            'main > section:last-child > p',
            "Toute la configuration actuelle sera remplacée par celle du fichier. Un aperçu montre d'abord ce qui change : rien n'est remplacé avant votre confirmation.",
        );
        $restoreForm = $crawler->filter('form[action="/admin/backups/restore-from-file"]');
        $this->assertSame(
            ['configuration_backup_restore[backupFile]', 'configuration_backup_restore[_token]'],
            $restoreForm->filter('input')->each(static fn (Crawler $input): string => (string) $input->attr('name')),
        );
        $this->assertSame('Fichier de sauvegarde (.json ou .json.enc)', $restoreForm->filter('label')->text());
        $this->assertSame('.json,.enc,application/json,application/octet-stream', $restoreForm->filter('input[type="file"]')->attr('accept'));
        $this->assertSame(
            "Fichier obtenu avec « Télécharger », ou copié depuis le dossier des sauvegardes d'une instance qui utilise la même clé de chiffrement. 1 Mo au maximum.",
            $restoreForm->filter('.help-text, .field-help, [id$="_help"]')->first()->text(),
        );
        $previewButton = $restoreForm->selectButton("Voir l'aperçu");
        $this->assertCount(1, $previewButton);
        $this->assertNull($previewButton->attr('class'));
    }

    public function testListWithoutAnyBackupShowsTheEmptyStateAndTheCreateButton(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', "Aucune sauvegarde pour l'instant.");
        self::assertSelectorTextContains('main', 'Les 30 plus récentes sont conservées.');
        $this->assertCount(0, $crawler->filter('table'));
        $this->assertCount(1, $crawler->selectButton('Créer une sauvegarde'));
    }

    public function testListWithoutScheduledRunExplainsWhatTheSchedulerBringsAndWhoActivatesIt(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            ["Exécution planifiée : non activée. Le service « scheduler » enregistre une sauvegarde « Planifiée » selon le calendrier choisi à l'installation, quand la configuration a changé depuis la dernière sauvegarde, et renvoie aux destinations les sauvegardes qui leur manquent. La personne qui a installé l'application peut l'activer."],
            $this->readScheduledBackupRunLines($crawler),
        );
    }

    /**
     * @return iterable<string, array{ConfigurationBackupRecordingStatus, string}>
     */
    public static function lastScheduledRunResultProvider(): iterable
    {
        yield 'identical configuration' => [
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            'Dernière exécution planifiée : 07/12/2026 03:00:00, configuration identique à la dernière sauvegarde, aucun fichier créé.',
        ];
        yield 'failure' => [
            ConfigurationBackupRecordingStatus::Failed,
            "Dernière exécution planifiée : 07/12/2026 03:00:00, échec, l'erreur est journalisée.",
        ];
    }

    #[DataProvider('lastScheduledRunResultProvider')]
    public function testListShowsTheDateAndResultOfTheLastScheduledRun(ConfigurationBackupRecordingStatus $status, string $expectedLine): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', $status, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame([$expectedLine], $this->readScheduledBackupRunLines($crawler));
        $this->assertCount(0, $crawler->filter('[data-scheduled-backup-run].warning'));
    }

    public function testAScheduleThatNeverRunsLeavesTheWebsiteUntouched(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY)],
            function (): void {
                $this->replaceBackupScheduleEnvironmentValue('0 0 31 2 *');
            },
        );

        $client->request('GET', '/admin/backups');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/delivery_van');
        self::assertResponseIsSuccessful();
    }

    public function testListShowsTheFirstExpectedRunWhenTheSchedulerStartedButHasNotRunYet(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->saveScheduledBackupRun(null, null, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame(
            ['Exécution planifiée : configurée, première exécution prévue le 08/12/2026 03:00:00.'],
            $this->readScheduledBackupRunLines($crawler),
        );
    }

    public function testListWarnsWhenTheExpectedRunIsOverdueAndKeepsTheLastRun(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-08 05:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame(
            [
                'Exécution planifiée en retard : elle était prévue le 08/12/2026 03:00:00. Vérifiez le service scheduler (docker compose logs scheduler).',
                'Dernière exécution planifiée : 07/12/2026 03:00:00, sauvegarde créée.',
            ],
            $this->readScheduledBackupRunLines($crawler),
        );
        $this->assertCount(1, $crawler->filter('p.warning[data-scheduled-backup-run]'));
    }

    public function testListWarnsWhenTheFirstExpectedRunIsOverdue(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->saveScheduledBackupRun(null, null, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-08 05:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame(
            ['Exécution planifiée en retard : elle était prévue le 08/12/2026 03:00:00. Vérifiez le service scheduler (docker compose logs scheduler).'],
            $this->readScheduledBackupRunLines($crawler),
        );
    }

    public function testRefusedFileRestoreShowsTheLastScheduledRunToo(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));
        $crawler = $client->request('GET', '/admin/backups');

        $refusedCrawler = $client->submit($crawler->selectButton("Voir l'aperçu")->form());

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            ['Dernière exécution planifiée : 07/12/2026 03:00:00, sauvegarde créée.'],
            $this->readScheduledBackupRunLines($refusedCrawler),
        );
    }

    public function testListWithoutDestinationSaysNoCopyLeavesTheServer(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], backupRetentionCount: '12');
        $this->saveBackupDestinationStatuses([
            self::SFTP_PASSWORD_DESTINATION => BackupDestinationStatus::neverAttempted()->withSuccess($this->createUtcDate('2026-12-07 02:00:00')),
        ]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            ['Copies hors du serveur', 'Restaurer depuis un fichier'],
            $crawler->filter('main h2')->each(static fn (Crawler $heading): string => $heading->text()),
        );
        $this->assertSame(
            [
                "Aucune copie hors du serveur : les sauvegardes restent uniquement sur ce serveur. La personne qui a installé l'application peut configurer un envoi par SFTP, S3 ou e-mail.",
                'Les 12 sauvegardes les plus récentes sont conservées sur ce serveur.',
            ],
            $crawler->filter('[data-backup-copies] > p')->each(static fn (Crawler $line): string => $line->text()),
        );
        $this->assertCount(0, $crawler->filter('[data-backup-destination]'));
        $this->assertCount(0, $crawler->filter('[data-backup-copies-frequency]'));
    }

    public function testListWithDestinationsWithoutScheduledRunSendsAfterEachModificationOnly(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY)],
            backupRetentionCount: '12',
            backupDestinations: self::SFTP_PASSWORD_DESTINATION_DSN,
        );

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(['Envoi après chaque modification.'], $this->readBackupCopiesFrequencyLines($crawler));
        $this->assertSame(
            'Les 12 sauvegardes les plus récentes sont conservées sur ce serveur et sur chaque destination SFTP ou S3 ; une destination e-mail garde tous les envois.',
            $crawler->filter('[data-backup-copies] > p')->eq(1)->text(),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function describableScheduleExpressionProvider(): iterable
    {
        yield 'every day' => ['0 3 * * *', 'Envoi après chaque modification et chaque jour à 3h.'];
        yield 'every monday' => ['30 3 * * 1', 'Envoi après chaque modification et chaque lundi à 3h30.'];
        yield 'every hour' => ['@hourly', 'Envoi après chaque modification et toutes les heures.'];
        yield 'not describable' => ['*/5 * * * *', 'Envoi après chaque modification et à chaque exécution planifiée, prochaine le 08/12/2026 03:00:00.'];
    }

    #[DataProvider('describableScheduleExpressionProvider')]
    public function testListWithDestinationsAndAScheduledRunTellsHowOftenTheSchedulerSends(string $scheduleExpression, string $expectedLine): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY)],
            backupDestinations: self::SFTP_PASSWORD_DESTINATION_DSN,
        );
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00', $scheduleExpression);
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame([$expectedLine], $this->readBackupCopiesFrequencyLines($crawler));
    }

    public function testListWithDestinationsAndAScheduledRunNotYetRunTellsHowOftenTheSchedulerSends(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY)],
            backupDestinations: self::SFTP_PASSWORD_DESTINATION_DSN,
        );
        $this->saveScheduledBackupRun(null, null, '2026-12-08 03:00:00', '0 3 * * *');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame(['Envoi après chaque modification et chaque jour à 3h.'], $this->readBackupCopiesFrequencyLines($crawler));
    }

    /**
     * @return iterable<string, array{string|null, ConfigurationBackupRecordingStatus|null, string}>
     */
    public static function overdueScheduledRunProvider(): iterable
    {
        yield 'describable schedule, last run eleven days ago' => ['2026-11-27 03:00:00', ConfigurationBackupRecordingStatus::Created, '0 3 * * *'];
        yield 'describable schedule, scheduler never ran' => [null, null, '0 3 * * *'];
        yield 'schedule the page cannot word' => ['2026-11-27 03:00:00', ConfigurationBackupRecordingStatus::Created, '*/5 * * * *'];
    }

    #[DataProvider('overdueScheduledRunProvider')]
    public function testListWithDestinationsAndAnOverdueScheduledRunPromisesNoScheduledSend(?string $ranAt, ?ConfigurationBackupRecordingStatus $status, string $scheduleExpression): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY)],
            backupDestinations: self::SFTP_PASSWORD_DESTINATION_DSN,
        );
        $this->saveScheduledBackupRun($ranAt, $status, '2026-11-28 03:00:00', $scheduleExpression);
        static::mockTime(new DateTimeImmutable('2026-12-08 05:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            ['Envoi après chaque modification. Exécution planifiée en retard : elle était prévue le 28/11/2026 03:00:00.'],
            $this->readBackupCopiesFrequencyLines($crawler),
        );
        $this->assertCount(1, $crawler->filter('p.warning[data-backup-copies-frequency]'));
    }

    public function testListWithoutDestinationShowsNoFrequencyEvenWithAScheduledRun(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->saveScheduledBackupRun('2026-12-07 03:00:00', ConfigurationBackupRecordingStatus::Created, '2026-12-08 03:00:00', '0 3 * * *');
        static::mockTime(new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertSame([], $this->readBackupCopiesFrequencyLines($crawler));
        $this->assertSelectorTextContains('[data-backup-copies]', 'Aucune copie hors du serveur');
    }

    public function testListShowsTheLastSendOfEachDestinationWithoutAnyCredential(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], backupDestinations: implode(' ', [
            self::SFTP_PASSWORD_DESTINATION_DSN,
            self::SFTP_PRIVATE_KEY_DESTINATION_DSN,
            self::AWS_S3_DESTINATION_DSN,
            self::S3_COMPATIBLE_DESTINATION_DSN,
        ]));
        $this->saveBackupDestinationStatuses([
            self::SFTP_PASSWORD_DESTINATION => BackupDestinationStatus::neverAttempted()
                ->withFailure($this->createUtcDate('2026-12-06 22:00:00'), BackupDestinationFailure::Unreachable)
                ->withSuccess($this->createUtcDate('2026-12-07 02:00:00')),
            self::AWS_S3_DESTINATION => BackupDestinationStatus::neverAttempted()
                ->withSuccess($this->createUtcDate('2026-12-05 02:00:00'))
                ->withFailure($this->createUtcDate('2026-12-07 02:00:00'), BackupDestinationFailure::AuthenticationRefused),
            self::S3_COMPATIBLE_DESTINATION => BackupDestinationStatus::neverAttempted()
                ->withInterruptedAttempt($this->createUtcDate('2026-12-07 02:00:00')),
        ]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            ['Copies hors du serveur', 'Restaurer depuis un fichier'],
            $crawler->filter('main h2')->each(static fn (Crawler $heading): string => $heading->text()),
        );
        $this->assertSame(
            [
                [
                    'SFTP – backup.example.com:22 – /srv/geoloc',
                    'Dernier envoi réussi : 07/12/2026 03:00:00',
                    'Dernière erreur : 06/12/2026 23:00:00. ' . BackupDestinationFailure::Unreachable->describeInFrench(),
                ],
                [
                    'SFTP – archive.example.com:2222 – /var/backups/geoloc',
                    'Dernier envoi réussi : jamais',
                    'Dernière erreur : aucune',
                ],
                [
                    'Stockage S3 – s3.eu-west-3.amazonaws.com – /geoloc-backups/production',
                    'Dernier envoi réussi : 05/12/2026 03:00:00',
                    "Dernière erreur : 07/12/2026 03:00:00. L'authentification a été refusée : vérifiez l'identifiant et le mot de passe, la clé privée ou la clé d'accès S3.",
                ],
                [
                    'Stockage S3 – storage.example.com:9000 – /geoloc',
                    'Dernier envoi réussi : jamais',
                    'Dernière erreur : aucune',
                ],
            ],
            $this->readBackupDestinationLines($crawler),
        );
    }

    public function testListShowsTheEmailDestinationAfterTheUrlOnesWithoutTheMailerSettings(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY)],
            backupDestinations: self::SFTP_PASSWORD_DESTINATION_DSN,
            backupEmailRecipients: 'Ops@Example.com, backup@example.org',
        );
        $this->saveBackupDestinationStatuses([
            'email://' => BackupDestinationStatus::neverAttempted()
                ->withSuccess($this->createUtcDate('2026-12-07 02:00:00')),
        ]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            [
                [
                    'SFTP – backup.example.com:22 – /srv/geoloc',
                    'Dernier envoi réussi : jamais',
                    'Dernière erreur : aucune',
                ],
                [
                    'E-mail – backup@example.org, ops@example.com',
                    'Dernier envoi réussi : 07/12/2026 03:00:00',
                    'Dernière erreur : aucune',
                ],
            ],
            $this->readBackupDestinationLines($crawler),
        );
        $this->assertSame(
            ['Tester la destination SFTP – backup.example.com:22 – /srv/geoloc', 'Envoyer un e-mail de test E-mail – backup@example.org, ops@example.com'],
            $crawler->filter('[data-backup-destination] button')->each(static fn (Crawler $button): string => $button->text()),
        );
        $responseContent = (string) $client->getResponse()->getContent();
        foreach (['smtp.secret-host.example', 'Mail-Password-List-1f6b', 'mail-user', 'geoloc-map@example.fr'] as $mailerSetting) {
            $this->assertStringNotContainsString($mailerSetting, $responseContent);
        }
    }

    public function testListNamesTheRecipientsTheMailServerRefusedBelowTheLastErrorAsAWarning(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings(
            [$this->buildDeliveryVanMap(self::SECRET_API_KEY)],
            backupEmailRecipients: 'ops@example.com, a-typo@example.org, b-typo@example.org',
        );
        $refusedAt = $this->createUtcDate('2026-12-07 03:00:00');
        $this->saveBackupDestinationStatuses([
            'email://' => BackupDestinationStatus::neverAttempted()
                ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
                ->withFailure($refusedAt, BackupDestinationFailure::RecipientRejected)
                ->withRecipientStatus('ops@example.com', new EmailRecipientDeliveryStatus('20261207T020000.000000Z-manual-1maps', null, null))
                ->withRecipientStatus('a-typo@example.org', new EmailRecipientDeliveryStatus(null, '20261207T020000.000000Z-manual-1maps', $refusedAt))
                ->withRecipientStatus('b-typo@example.org', new EmailRecipientDeliveryStatus(null, '20261207T020000.000000Z-manual-1maps', $refusedAt)),
        ]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $lines = $this->readBackupDestinationLines($crawler)[0];
        $this->assertCount(4, $lines);
        $this->assertSame(
            'Destinataires refusés par le serveur d\'envoi : a-typo@example.org, b-typo@example.org. Corrigez les adresses dans GEOLOC_BACKUP_EMAIL_RECIPIENTS : une adresse de nouveau acceptée reçoit les sauvegardes manquées, une nouvelle adresse reçoit la plus récente.',
            $lines[3],
        );
        $this->assertCount(2, $crawler->filter('[data-backup-destination] p.warning'));
    }

    public function testListShowsNoRefusedRecipientLineWhenNoRecipientIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], backupEmailRecipients: 'ops@example.com');
        $this->saveBackupDestinationStatuses([
            'email://' => BackupDestinationStatus::neverAttempted()
                ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
                ->withRecipientStatus('ops@example.com', new EmailRecipientDeliveryStatus('20261207T020000.000000Z-manual-1maps', null, null)),
        ]);

        $crawler = $client->request('GET', '/admin/backups');

        $this->assertCount(3, $this->readBackupDestinationLines($crawler)[0]);
        $this->assertSelectorTextNotContains('[data-backup-destination]', 'refusé');
    }

    public function testListDoesNotNameARefusedRecipientRemovedFromTheListAndKeepsTheDates(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], backupEmailRecipients: 'ops@example.com, fixed@example.org');
        $refusedAt = $this->createUtcDate('2026-12-07 03:00:00');
        $this->saveBackupDestinationStatuses([
            'email://' => BackupDestinationStatus::neverAttempted()
                ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
                ->withFailure($refusedAt, BackupDestinationFailure::RecipientRejected)
                ->withRecipientStatus('ops@example.com', new EmailRecipientDeliveryStatus('20261207T020000.000000Z-manual-1maps', null, null))
                ->withRecipientStatus('a-typo@example.org', new EmailRecipientDeliveryStatus(null, '20261207T020000.000000Z-manual-1maps', $refusedAt)),
        ]);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $lines = $this->readBackupDestinationLines($crawler)[0];
        $this->assertCount(3, $lines);
        $this->assertSame('Dernier envoi réussi : 07/12/2026 03:00:00', $lines[1]);
        $this->assertSelectorTextNotContains('[data-backup-destination]', 'a-typo@example.org');
    }

    public function testFailureSinceTheLastSuccessIsTheOnlyErrorShownAsAWarning(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], backupDestinations: implode(' ', [
            self::SFTP_PASSWORD_DESTINATION_DSN,
            self::AWS_S3_DESTINATION_DSN,
            self::S3_COMPATIBLE_DESTINATION_DSN,
        ]));
        $this->saveBackupDestinationStatuses([
            self::SFTP_PASSWORD_DESTINATION => BackupDestinationStatus::neverAttempted()
                ->withFailure($this->createUtcDate('2026-12-06 22:00:00'), BackupDestinationFailure::Unreachable)
                ->withSuccess($this->createUtcDate('2026-12-07 02:00:00')),
            self::AWS_S3_DESTINATION => BackupDestinationStatus::neverAttempted()
                ->withSuccess($this->createUtcDate('2026-12-05 02:00:00'))
                ->withFailure($this->createUtcDate('2026-12-07 02:00:00'), BackupDestinationFailure::AuthenticationRefused),
            self::S3_COMPATIBLE_DESTINATION => BackupDestinationStatus::neverAttempted()
                ->withFailure($this->createUtcDate('2026-12-07 02:00:00'), BackupDestinationFailure::BucketNotFound),
        ]);

        $crawler = $client->request('GET', '/admin/backups');

        $warningLinesByDestination = $crawler->filter('[data-backup-destination]')->each(
            static fn (Crawler $destinationBlock): int => $destinationBlock->filter('p.warning')->count(),
        );
        $this->assertSame([0, 1, 1], $warningLinesByDestination);
        $this->assertStringStartsWith('Dernière erreur : 07/12/2026 03:00:00. ', $crawler->filter('[data-backup-destination] p.warning')->first()->text());
    }

    public function testListShowsNoDestinationCredential(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], backupDestinations: implode(' ', [
            self::SFTP_PASSWORD_DESTINATION_DSN,
            self::SFTP_PRIVATE_KEY_DESTINATION_DSN,
            self::AWS_S3_DESTINATION_DSN,
        ]));
        $this->saveBackupDestinationStatuses([
            self::SFTP_PRIVATE_KEY_DESTINATION => BackupDestinationStatus::neverAttempted()
                ->withFailure($this->createUtcDate('2026-12-07 02:00:00'), BackupDestinationFailure::PrivateKeyUnreadable),
        ]);

        $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertResponseHoldsNoDestinationCredential((string) $client->getResponse()->getContent());
    }

    public function testRefusedFileRestoreShowsTheDestinationsToo(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], backupDestinations: implode(' ', [
            self::SFTP_PASSWORD_DESTINATION_DSN,
            self::AWS_S3_DESTINATION_DSN,
        ]));
        $this->saveBackupDestinationStatuses([
            self::AWS_S3_DESTINATION => BackupDestinationStatus::neverAttempted()->withSuccess($this->createUtcDate('2026-12-07 02:00:00')),
        ]);
        $crawler = $client->request('GET', '/admin/backups');

        $refusedCrawler = $client->submit($crawler->selectButton("Voir l'aperçu")->form());

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            [
                [
                    'SFTP – backup.example.com:22 – /srv/geoloc',
                    'Dernier envoi réussi : jamais',
                    'Dernière erreur : aucune',
                ],
                [
                    'Stockage S3 – s3.eu-west-3.amazonaws.com – /geoloc-backups/production',
                    'Dernier envoi réussi : 07/12/2026 03:00:00',
                    'Dernière erreur : aucune',
                ],
            ],
            $this->readBackupDestinationLines($refusedCrawler),
        );
        $this->assertResponseHoldsNoDestinationCredential((string) $client->getResponse()->getContent());
    }

    public function testNavigationLinksToThePageAndMarksItAsTheCurrentPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $crawler = $client->request('GET', '/admin/backups');
        $client->submit($crawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $this->assertMatchesRegularExpression('/^20261206T090000\.\d{6}Z-manual-1maps\.json\.enc$/', $backupFileNames[0]);
        $listCrawler = $client->followRedirect();
        $this->assertSame('Sauvegarde créée : 06/12/2026 10:00:00.', $listCrawler->filter('p[role="status"]')->text());
        $this->assertCount(1, $listCrawler->filter('tbody tr'));

        static::mockTime(new DateTimeImmutable('2026-12-06 10:05:00'));
        $client->submit($listCrawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertSame($backupFileNames, $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="status"]',
            'La configuration est identique à la sauvegarde du 06/12/2026 10:00:00 : aucun fichier créé.',
        );
    }

    public function testCreatingWithoutAnyMapWritesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([]);

        $crawler = $client->request('GET', '/admin/backups');
        $client->submit($crawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="status"]', 'La configuration ne contient aucune carte : aucun fichier créé.');
    }

    public function testCreatingIsRefusedWhenAnObjectCannotBeDecrypted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->alterStoredQueryParameters('Van');

        $crawler = $client->request('GET', '/admin/backups');
        $client->submit($crawler->selectButton('Créer une sauvegarde')->form());

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="alert"]',
            'La sauvegarde a été refusée : des objets ne peuvent pas être déchiffrés. Objets concernés : carte « delivery_van », objet « Van ».',
        );
    }

    public function testDownloadAnswersTheDecryptedConfigurationAsAJsonFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $crawler = $client->request('GET', '/admin/backups');
        file_put_contents($this->getBackupFilePath($backup), 'altered contents');

        $client->submit($crawler->filter('form[action="/admin/backups/' . $backup->id . '/download"]')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="alert"]',
            'La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance.',
        );
        $this->assertStringNotContainsString($this->getTemporarySqliteDirectory(), (string) $client->getResponse()->getContent());
    }

    public function testDownloadOfABackupThatCannotBeReadTellsToCheckThePermissions(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], keepKernelBetweenRequests: true);
        $backupFilesystem = $this->useBackupStoreWithUnreadableFiles();
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $crawler = $client->request('GET', '/admin/backups');
        $backupFilesystem->makeUnreadable($this->getBackupFilePath($backup));

        $client->submit($crawler->filter('form[action="/admin/backups/' . $backup->id . '/download"]')->form());

        self::assertResponseRedirects('/admin/backups', 303);
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', 'La sauvegarde ne peut pas être lue : vérifiez les droits de son fichier et du dossier des sauvegardes sur le serveur.');
        $this->assertStringNotContainsString($this->getTemporarySqliteDirectory(), (string) $client->getResponse()->getContent());
    }

    public function testDownloadOfABackupDeletedMeanwhileSaysItNoLongerExists(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap(self::SECRET_API_KEY)], keepKernelBetweenRequests: true);
        $backupFilesystem = $this->useBackupStoreWithUnreadableFiles();
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Manual);
        $crawler = $client->request('GET', '/admin/backups');
        $backupFilesystem->deleteWhenRead($this->getBackupFilePath($backup));

        $client->submit($crawler->filter('form[action="/admin/backups/' . $backup->id . '/download"]')->form());

        self::assertResponseRedirects('/admin/backups', 303);
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', "La sauvegarde n'existe plus : son fichier a été supprimé.");
    }

    public function testDeleteConfirmationPageDeletesNothing(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);

        $crawler = $client->request('GET', '/admin/backups/' . $backup->id . '/delete');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Supprimer la sauvegarde du 06/12/2026 10:00:00 ?');
        $this->assertSame('Supprimer définitivement', $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin/backups', $crawler->selectLink('Annuler')->attr('href'));
        $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($crawler);
        $this->assertBreadcrumbLeadsBackTo($crawler, 'Sauvegardes', '/admin/backups', 'Suppression');
        $this->assertCount(1, $this->findBackupFileNames());
    }

    public function testListHoldsTheDeleteConfirmationOfEachBackupInADialog(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $deleteLink = $crawler->filter('tbody tr a[data-confirmation-dialog]');
        $this->assertSame('/admin/backups/' . $backup->id . '/delete', $deleteLink->attr('href'));
        $dialog = $crawler->filter('dialog#' . $deleteLink->attr('data-confirmation-dialog'));
        $this->assertCount(1, $dialog);
        $this->assertSame($dialog->attr('id') . '-title', $dialog->attr('aria-labelledby'));
        $this->assertSame('Supprimer la sauvegarde du 06/12/2026 10:00:00 ?', $dialog->filter('h2')->text());
        $this->assertSame('Modification, 1 carte.', $dialog->filter('p')->text());
        $firstControl = $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($dialog);
        $this->assertSame('button', $firstControl->nodeName());
        $this->assertTrue($firstControl->matches('[autofocus][data-confirmation-dialog-close]'));
        $this->assertCount(1, $this->findBackupFileNames());

        $client->submit($dialog->selectButton('Supprimer définitivement')->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([], $this->findBackupFileNames());
    }

    public function testDeletionRemovesOnlyThatBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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

    #[Group('slow')]
    public function testDeletionWhileAnotherProcessHoldsTheBackupLockShowsAnErrorAndKeepsTheFile(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $backup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);
        $crawler = $client->request('GET', '/admin/backups/' . $backup->id . '/delete');
        $deleteForm = $crawler->selectButton('Supprimer définitivement')->form();
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->getTemporarySqliteDirectory() . '/backups', ConfigurationBackupStore::CONFIGURATION_BACKUP_LOCK_NAME);

        try {
            $client->submit($deleteForm);
        } finally {
            $lockHolderProcess->stop(0);
        }

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups/' . $backup->id . '/delete');
        $this->assertSame([$backup->id . '.json.enc'], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', 'La suppression a échoué : une autre opération sur les sauvegardes est en cours. Réessayez dans un instant.');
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
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $existingBackup = $this->writeBackupOfTheCurrentConfiguration(ConfigurationBackupReason::Modification);
        $this->alterTheStoredConfiguration();

        $client->request('POST', '/admin/backups/create', $this->buildRefusedTokenParameters($client, $refusedTokenKind, $existingBackup));

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([$existingBackup->id . '.json.enc'], $this->findBackupFileNames());
        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', ExpiredFormMessage::TEXT);
    }

    #[DataProvider('refusedTokenKindProvider')]
    public function testDownloadWithoutAValidTokenIsRefused(string $refusedTokenKind): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        self::assertSelectorTextSame('p[role="alert"]', ExpiredFormMessage::TEXT);
    }

    #[DataProvider('refusedTokenKindProvider')]
    public function testDeletionWithoutAValidTokenIsRefused(string $refusedTokenKind): void
    {
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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
        self::assertSelectorTextSame('p[role="alert"]', ExpiredFormMessage::TEXT);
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
        $client = $this->createLoggedInAdministrationClientWithBackupSettings([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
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

    private function saveScheduledBackupRun(?string $ranAt, ?ConfigurationBackupRecordingStatus $status, string $nextRunAt, string $scheduleExpression = '0 3 * * *'): void
    {
        $runStore = static::getContainer()->get(ScheduledConfigurationBackupRunStore::class);
        $this->assertInstanceOf(ScheduledConfigurationBackupRunStore::class, $runStore);

        $ranAtDate = null === $ranAt ? null : new DateTimeImmutable($ranAt);
        $runStore->save(new ScheduledConfigurationBackupRun($ranAtDate, $status, new DateTimeImmutable($nextRunAt), $scheduleExpression));
    }

    /**
     * @return list<string>
     */
    private function readScheduledBackupRunLines(Crawler $crawler): array
    {
        return $crawler->filter('[data-scheduled-backup-run]')->each(static fn (Crawler $line): string => $line->text());
    }

    /**
     * @return list<string>
     */
    private function readBackupCopiesFrequencyLines(Crawler $crawler): array
    {
        return $crawler->filter('[data-backup-copies-frequency]')->each(static fn (Crawler $line): string => $line->text());
    }

    /**
     * @return list<list<string>> per destination, its heading then its lines
     */
    private function readBackupDestinationLines(Crawler $crawler): array
    {
        return $crawler->filter('[data-backup-destination]')->each(
            static fn (Crawler $destinationBlock): array => $destinationBlock->filter('h3, p')->each(
                static fn (Crawler $line): string => $line->text(),
            ),
        );
    }

    /**
     * @param array<string, BackupDestinationStatus> $statusesByDescribedDestination
     */
    private function saveBackupDestinationStatuses(array $statusesByDescribedDestination): void
    {
        $statusStore = static::getContainer()->get(BackupDestinationStatusStore::class);
        $this->assertInstanceOf(BackupDestinationStatusStore::class, $statusStore);

        $statusStore->saveAll($statusesByDescribedDestination);
    }

    private function assertResponseHoldsNoDestinationCredential(string $responseContent): void
    {
        $destinationCredentials = [
            self::SFTP_USER_NAME,
            self::SFTP_PASSWORD,
            self::SFTP_PRIVATE_KEY_PATH,
            self::SFTP_PRIVATE_KEY_PASSPHRASE,
            self::S3_ACCESS_KEY_ID,
            self::S3_SECRET_ACCESS_KEY,
        ];

        foreach ($destinationCredentials as $destinationCredential) {
            $this->assertStringNotContainsString($destinationCredential, $responseContent);
        }
    }

    private function alterTheStoredConfiguration(): void
    {
        $this->getDatabaseConnection()->executeStatement('UPDATE map_definition SET default_zoom_level = 15');
    }

    private function formatSizeInKilobytes(ConfigurationBackup $backup): string
    {
        return number_format($backup->sizeInBytes / 1024, 1, ',', ' ') . ' Ko';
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

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function createLoggedInAdministrationClientWithBackupSettings(array $pivotMapConfigurations, ?string $backupRetentionCount = null, string $backupDestinations = '', string $backupEmailRecipients = ''): KernelBrowser
    {
        return $this->createLoggedInAdministrationClientWithMaps(
            $pivotMapConfigurations,
            function () use ($backupRetentionCount, $backupDestinations, $backupEmailRecipients): void {
                if (null !== $backupRetentionCount) {
                    $this->replaceBackupRetentionCountEnvironmentValue($backupRetentionCount);
                }
                $this->replaceBackupDestinationsEnvironmentValue($backupDestinations);
                if ('' !== $backupEmailRecipients) {
                    $this->replaceBackupEmailRecipientsEnvironmentValue($backupEmailRecipients);
                    $this->replaceBackupEmailSenderEnvironmentValue('geoloc-map@example.fr');
                    $this->replaceMailerDsnEnvironmentValue('smtp://mail-user:Mail-Password-List-1f6b@smtp.secret-host.example:587');
                }
            },
        );
    }
}
