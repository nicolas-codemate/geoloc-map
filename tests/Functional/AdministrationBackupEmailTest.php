<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestinationStatus;
use App\Service\BackupDestinationStatusStore;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\ProgrammableMailerTransport;
use App\Tests\Support\SlowSmtpServerTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Process\Process;

class AdministrationBackupEmailTest extends WebTestCase
{
    use LoggedInAdministrationClientTrait;
    use SlowSmtpServerTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-e-mail-5c8a1d';

    private const string MAILER_HOST = 'smtp.secret-host.example';

    private const string SERVER_NAME = 'https://carte.example.fr';

    private const string EMAIL_DESTINATION_LABEL = 'E-mail – ops@example.com';

    private const string EMAIL_DESTINATION = 'email://ops@example.com';

    private const string TEST_BUTTON_LABEL = 'Envoyer un e-mail de test';

    private const array FLEET_WITH_A_SECRET_QUERY_PARAMETER = [
        'mapName' => 'fleet',
        'objects' => [
            ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_API_KEY], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
        ],
    ];

    private ?Process $slowSmtpServerProcess = null;

    protected function tearDown(): void
    {
        $this->slowSmtpServerProcess?->stop(0);
        $this->slowSmtpServerProcess = null;

        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();
        $rateLimiterPool = static::getContainer()->get('cache.rate_limiter');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testWithoutRecipientSavingAMapSendsNoEmailAndThePageHasNoEmailBlock(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients(emailRecipients: '');

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $this->assertCount(1, $this->findBackupFileNames());
        $this->assertSame([], $this->getMailerTransport($client)->listSentEmails());
        $crawler = $client->request('GET', '/admin/backups');
        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-backup-destination]'));
    }

    public function testSavingAMapSendsOneEmailWhoseAttachmentIsTheNewestSnapshot(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients();

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $sentEmails = $this->getMailerTransport($client)->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertSame(['ops@example.com'], array_map(static fn (Address $address): string => $address->getAddress(), $sentEmails[0]->getTo()));
        $attachments = $sentEmails[0]->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame($backupFileNames[0], $attachments[0]->getFilename());
        $this->assertSame((string) file_get_contents($this->getTemporarySqliteDirectory() . '/backups/' . $backupFileNames[0]), $attachments[0]->getBody());
    }

    public function testTwoManualBackupsOfAnUnchangedConfigurationSendOneEmailOnly(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients();

        $this->createManualBackupTwice($client);

        $this->assertCount(1, $this->findBackupFileNames());
        $this->assertCount(1, $this->getMailerTransport($client)->listSentEmails());
    }

    public function testNeitherTheAttachmentNorTheBodyHoldsAPlaintextSecret(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients();

        $this->saveFleetZoomLevel($client);

        $sentEmails = $this->getMailerTransport($client)->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $sentEmails[0]->getTextBody());
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $sentEmails[0]->getSubject());
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $sentEmails[0]->getAttachments()[0]->getBody());
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $sentEmails[0]->toString());
    }

    public function testAMailServerThatIsDownKeepsTheSaveAndTheLocalSnapshotAndShowsTheCauseWithoutTheServerAddress(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients();
        $this->getMailerTransport($client)->failSendsWith(new TransportException(sprintf('Connection could not be established with host "%s:587"', self::MAILER_HOST)));

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $this->assertCount(1, $this->findBackupFileNames());
        $this->assertSame([], $this->getMailerTransport($client)->listSentEmails());
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame('La carte « fleet » a été modifiée.', $redirectedCrawler->filter('p[role="status"]')->text());
        $this->assertCount(0, $redirectedCrawler->filter('p[role="alert"]'));

        $backupsCrawler = $client->request('GET', '/admin/backups');

        $warnings = $backupsCrawler->filter('[data-backup-destination] p.warning')->each(static fn (Crawler $warning): string => $warning->text());
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('Dernière erreur : ', $warnings[0]);
        $this->assertStringEndsWith(BackupDestinationFailure::MailServerUnreachable->describeInFrench(), $warnings[0]);
        $this->assertResponseHoldsNoMailerSetting($client);
    }

    public function testASlowMailServerStopsTheSendWithinItsTimeLimitAndShowsTheFailure(): void
    {
        [$this->slowSmtpServerProcess, $slowServerPort] = $this->startSlowSmtpServerProcess(secondsBeforeEachReply: 3.0);
        $slowServerAddress = '127.0.0.1:' . $slowServerPort;
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients(mailerDsn: 'smtp://' . $slowServerAddress);

        $startedAtInNanoseconds = hrtime(true);
        $this->saveFleetZoomLevel($client);
        $secondsTheSaveTook = (hrtime(true) - $startedAtInNanoseconds) / 1_000_000_000;

        self::assertResponseStatusCodeSame(303);
        $this->assertGreaterThan(7.5, $secondsTheSaveTook);
        $this->assertLessThan(10.0, $secondsTheSaveTook);
        $this->assertCount(1, $this->findBackupFileNames());
        $this->assertSame([], $this->getMailerTransport($client)->listSentEmails());
        $backupsCrawler = $client->request('GET', '/admin/backups');
        $warnings = $backupsCrawler->filter('[data-backup-destination] p.warning')->each(static fn (Crawler $warning): string => $warning->text());
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('Dernière erreur : ', $warnings[0]);
        $this->assertStringEndsWith(BackupDestinationFailure::MailServerUnreachable->describeInFrench(), $warnings[0]);
        $this->assertResponseHoldsNoMailerSetting($client, [$slowServerAddress]);
    }

    public function testTwoUnsentSnapshotsOnASlowMailServerKeepTheSaveWithinTheTimeBudgetAndShowTheFailure(): void
    {
        [$this->slowSmtpServerProcess, $slowServerPort] = $this->startSlowSmtpServerProcess(secondsBeforeEachReply: 1.2);
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients(mailerDsn: 'smtp://127.0.0.1:' . $slowServerPort);
        $this->getMailerTransport($client)->failSendsWith(new TransportException('Connection could not be established'));
        $backupsCrawler = $client->request('GET', '/admin/backups');
        $client->submit($backupsCrawler->selectButton('Créer une sauvegarde')->form());
        $this->getStatusStore($client)->saveAll([self::EMAIL_DESTINATION => new BackupDestinationStatus(null, null, null, null, '20260101T000000.000000Z-manual-1maps')]);
        $this->getMailerTransport($client)->failSendsWith(null);

        $startedAtInNanoseconds = hrtime(true);
        $this->saveFleetZoomLevel($client);
        $secondsTheSaveTook = (hrtime(true) - $startedAtInNanoseconds) / 1_000_000_000;

        self::assertResponseStatusCodeSame(303);
        $this->assertLessThan(11.0, $secondsTheSaveTook);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(2, $backupFileNames);
        $this->assertCount(1, $this->getMailerTransport($client)->listSentEmails());
        $emailDestinationStatus = $this->getStatusStore($client)->findAll()[self::EMAIL_DESTINATION];
        $this->assertSame(basename($backupFileNames[0], '.json.enc'), $emailDestinationStatus->lastSentBackupId);
        $this->assertSame(BackupDestinationFailure::MailServerUnreachable, $emailDestinationStatus->lastFailure);
        $backupsCrawler = $client->request('GET', '/admin/backups');
        $warnings = $backupsCrawler->filter('[data-backup-destination] p.warning')->each(static fn (Crawler $warning): string => $warning->text());
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('Dernière erreur : ', $warnings[0]);
        $this->assertStringEndsWith(BackupDestinationFailure::MailServerUnreachable->describeInFrench(), $warnings[0]);
    }

    public function testTheTestButtonSendsATestEmailWithoutAttachmentAndSaysSo(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients();

        $redirectedCrawler = $this->clickTestButton($client);

        $this->assertSame(
            ['Test de la destination ' . self::EMAIL_DESTINATION_LABEL . '. L\'e-mail de test a été accepté par le serveur d\'envoi : vérifiez qu\'il est arrivé chez chaque destinataire, indésirables compris.'],
            $this->readFlashMessages($redirectedCrawler, 'status'),
        );
        $this->assertSame([], $this->readFlashMessages($redirectedCrawler, 'alert'));
        $sentEmails = $this->getMailerTransport($client)->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertStringContainsString('Test', (string) $sentEmails[0]->getSubject());
        $this->assertSame([], $sentEmails[0]->getAttachments());
        $this->assertSame([], glob($this->getTemporarySqliteDirectory() . '/backups/*.json.enc') ?: []);
    }

    public function testAFailedTestShowsTheCauseAndLeavesTheStatusOfTheDestinationUnchanged(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients();
        $this->getMailerTransport($client)->failSendsWith(new TransportException(sprintf('Failed to authenticate on SMTP server at "%s"', self::MAILER_HOST), 535));

        $redirectedCrawler = $this->clickTestButton($client);

        $this->assertSame(
            ['Test de la destination ' . self::EMAIL_DESTINATION_LABEL . '. ' . BackupDestinationFailure::MailAuthenticationRefused->describeInFrench()],
            $this->readFlashMessages($redirectedCrawler, 'alert'),
        );
        $this->assertSame([], $this->readFlashMessages($redirectedCrawler, 'status'));
        $this->assertSame(
            ['Dernier envoi réussi : jamais', 'Dernière erreur : aucune'],
            $redirectedCrawler->filter('[data-backup-destination] p')->each(static fn (Crawler $line): string => $line->text()),
        );
        $this->assertSame([], $this->getStatusStore($client)->findAll());
        $this->assertResponseHoldsNoMailerSetting($client);
    }

    private function createManualBackupTwice(KernelBrowser $client): void
    {
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $crawler = $client->request('GET', '/admin/backups');
            $client->submit($crawler->selectButton('Créer une sauvegarde')->form());
            self::assertResponseRedirects('/admin/backups');
        }
    }

    private function saveFleetZoomLevel(KernelBrowser $client): void
    {
        $mapId = $this->fetchMapId('fleet');
        $crawler = $client->request('GET', '/admin/maps/' . $mapId . '/edit');
        $client->submit($crawler->selectButton('Enregistrer')->form(['map_settings[defaultZoomLevel]' => '15']));
    }

    /**
     * @return Crawler the "Sauvegardes" page the test redirects to
     */
    private function clickTestButton(KernelBrowser $client): Crawler
    {
        $crawler = $client->request('GET', '/admin/backups');
        $testForm = $crawler->filter('[data-backup-destination]')->selectButton(self::TEST_BUTTON_LABEL)->form();

        $client->submit($testForm);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');

        return $client->followRedirect();
    }

    /**
     * @return list<string>
     */
    private function readFlashMessages(Crawler $crawler, string $flashRole): array
    {
        return $crawler->filter(sprintf('body > p[role="%s"]', $flashRole))->each(static fn (Crawler $flash): string => $flash->text());
    }

    /**
     * @return list<string>
     */
    private function findBackupFileNames(): array
    {
        $backupFilePaths = glob($this->getTemporarySqliteDirectory() . '/backups/*.json.enc');
        $this->assertIsArray($backupFilePaths);

        return array_map(basename(...), $backupFilePaths);
    }

    /**
     * @param list<string> $additionalMailerSettings
     */
    private function assertResponseHoldsNoMailerSetting(KernelBrowser $client, array $additionalMailerSettings = []): void
    {
        $responseContent = (string) $client->getResponse()->getContent();

        foreach ([self::MAILER_HOST, 'geoloc-map@example.fr', ...$additionalMailerSettings] as $mailerSetting) {
            $this->assertStringNotContainsString($mailerSetting, $responseContent);
        }
    }

    private function getMailerTransport(KernelBrowser $client): ProgrammableMailerTransport
    {
        $mailerTransport = $client->getContainer()->get(ProgrammableMailerTransport::class);
        $this->assertInstanceOf(ProgrammableMailerTransport::class, $mailerTransport);

        return $mailerTransport;
    }

    private function getStatusStore(KernelBrowser $client): BackupDestinationStatusStore
    {
        $statusStore = $client->getContainer()->get(BackupDestinationStatusStore::class);
        $this->assertInstanceOf(BackupDestinationStatusStore::class, $statusStore);

        return $statusStore;
    }

    /**
     * The client keeps its kernel between requests, so the mailer transport that records the e-mails survives the redirect.
     */
    private function createLoggedInAdministrationClientWithEmailRecipients(string $emailRecipients = 'ops@example.com', ?string $mailerDsn = null): KernelBrowser
    {
        return $this->createLoggedInAdministrationClientWithMaps(
            [self::FLEET_WITH_A_SECRET_QUERY_PARAMETER],
            function () use ($emailRecipients, $mailerDsn): void {
                if (null !== $mailerDsn) {
                    $this->replaceMailerDsnEnvironmentValue($mailerDsn);
                }
                $this->replaceBackupEmailRecipientsEnvironmentValue($emailRecipients);
                $this->replaceBackupEmailSenderEnvironmentValue('' === $emailRecipients ? '' : 'geoloc-map@example.fr');
                $this->replaceServerNameEnvironmentValue(self::SERVER_NAME);
            },
            keepKernelBetweenRequests: true,
        );
    }
}
