<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestinationStatus;
use App\Model\EmailRecipientDeliveryStatus;
use App\Service\BackupDestinationStatusStore;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\ProgrammableMailerTransport;
use App\Tests\Support\SlowSmtpServerTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;

class AdministrationBackupEmailTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use LoggedInAdministrationClientTrait;
    use SlowSmtpServerTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-e-mail-5c8a1d';

    private const string MAILER_HOST = 'smtp.secret-host.example';

    private const string SERVER_NAME = 'https://carte.example.fr';

    private const string EMAIL_DESTINATION_LABEL = 'E-mail – ops@example.com';

    private const string EMAIL_STATUS_FILE_KEY = 'email://';

    private const string TEST_BUTTON_LABEL = 'Envoyer un e-mail de test';

    private const array FLEET_WITH_A_SECRET_QUERY_PARAMETER = [
        'mapName' => 'fleet',
        'objects' => [
            ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_API_KEY], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
        ],
    ];

    protected function tearDown(): void
    {
        $this->stopSlowSmtpServer();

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
        $this->assertSame(['ops@example.com'], ProgrammableMailerTransport::listRecipientAddresses($sentEmails[0]));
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
        $this->assertSame('La carte « fleet » a été modifiée.', $redirectedCrawler->filter('p[role="status"]')->text());
        $this->assertCount(0, $redirectedCrawler->filter('p[role="alert"]'));

        $this->assertTheOnlyDestinationWarningIsAnUnreachableMailServer($client);
        $this->assertResponseHoldsNoMailerSetting($client);
    }

    #[Group('slow')]
    public function testASlowMailServerStopsTheSendWithinItsTimeLimitAndShowsTheFailure(): void
    {
        $secondsBeforeEachReply = 3.0;
        $slowServerPort = $this->startSlowSmtpServer(secondsBeforeEachReply: $secondsBeforeEachReply);
        $slowServerAddress = '127.0.0.1:' . $slowServerPort;
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients(mailerDsn: 'smtp://' . $slowServerAddress);

        $startedAtInNanoseconds = hrtime(true);
        $this->saveFleetZoomLevel($client);
        $secondsTheSaveTook = (hrtime(true) - $startedAtInNanoseconds) / 1_000_000_000;

        self::assertResponseStatusCodeSame(303);
        // Six replies before QUIT: greeting, EHLO, MAIL, RCPT, DATA and end of data.
        $secondsTheServerNeedsToFinish = 6 * $secondsBeforeEachReply;
        $this->assertGreaterThan(7.5, $secondsTheSaveTook);
        $this->assertLessThan($secondsTheServerNeedsToFinish, $secondsTheSaveTook);
        $this->assertCount(1, $this->findBackupFileNames());
        $this->assertSame([], $this->getMailerTransport($client)->listSentEmails());
        $this->assertTheOnlyDestinationWarningIsAnUnreachableMailServer($client);
        $this->assertResponseHoldsNoMailerSetting($client, [$slowServerAddress]);
    }

    #[Group('slow')]
    public function testTwoUnsentSnapshotsOnASlowMailServerKeepTheSaveWithinTheTimeBudgetAndShowTheFailure(): void
    {
        $mockClock = static::mockTime();
        $slowServerPort = $this->startSlowSmtpServer(secondsBeforeEachReply: 0.2);
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients(mailerDsn: 'smtp://127.0.0.1:' . $slowServerPort);
        $this->getMailerTransport($client)->failSendsWith(new TransportException('Connection could not be established'));
        $backupsCrawler = $client->request('GET', '/admin/backups');
        $client->submit($backupsCrawler->selectButton('Créer une sauvegarde')->form());
        $this->getStatusStore($client)->saveAll([self::EMAIL_STATUS_FILE_KEY => new BackupDestinationStatus(null, null, null, null, ['ops@example.com' => new EmailRecipientDeliveryStatus('20260101T000000.000000Z-manual-1maps', null, null)])]);
        $this->getMailerTransport($client)->failSendsWith(null);
        $mockClock->sleep(60);
        // The first e-mail uses 9.5 s of the 10 s budget, so the second one has 0.5 s, less than the server needs.
        $sendCount = 0;
        $this->getMailerTransport($client)->runBeforeEachSend(static function () use ($mockClock, &$sendCount): void {
            if (1 === ++$sendCount) {
                $mockClock->sleep(9.5);
            }
        });

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(2, $backupFileNames);
        $this->assertSame(2, $sendCount);
        $this->assertCount(1, $this->getMailerTransport($client)->listSentEmails());
        $emailDestinationStatus = $this->getStatusStore($client)->findAll()[self::EMAIL_STATUS_FILE_KEY];
        $this->assertSame(basename($backupFileNames[0], '.json.enc'), $emailDestinationStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertSame(BackupDestinationFailure::MailServerUnreachable, $emailDestinationStatus->lastFailure);
        $this->assertTheOnlyDestinationWarningIsAnUnreachableMailServer($client);
    }

    public function testARecipientTheMailServerRefusesDoesNotKeepTheOtherRecipientFromTheSnapshotAndTheBackupsPageNamesIt(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients('ops@example.com, zz-typo@example.org');
        $this->getMailerTransport($client)->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException(sprintf('Expected response code "250/251/252" but got code "550" from "%s"', self::MAILER_HOST), 550));

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNames);
        $sentEmails = $this->getMailerTransport($client)->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertSame(['ops@example.com'], ProgrammableMailerTransport::listRecipientAddresses($sentEmails[0]));
        $this->assertSame($backupFileNames[0], $sentEmails[0]->getAttachments()[0]->getFilename());

        $backupsCrawler = $client->request('GET', '/admin/backups');
        $warnings = $backupsCrawler->filter('[data-backup-destination] p.warning')->each(static fn (Crawler $warning): string => $warning->text());
        $this->assertContains(
            'Destinataire refusé par le serveur d\'envoi : zz-typo@example.org. Corrigez l\'adresse dans GEOLOC_BACKUP_EMAIL_RECIPIENTS : une adresse de nouveau acceptée reçoit les sauvegardes manquées, une nouvelle adresse reçoit la plus récente.',
            $warnings,
        );
        $this->assertResponseHoldsNoMailerSetting($client);
    }

    public function testAChangeOfTheRecipientsKeepsTheDatesOfThePageAndSendsNothingTwice(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients('ops@example.com, boss@example.com');
        $this->saveFleetZoomLevel($client);
        $firstBackupFileNames = $this->findBackupFileNames();
        $this->assertCount(1, $firstBackupFileNames);
        $emailsSentBeforeTheChange = $this->listSentEmailRecipientsAndAttachments($client);
        $this->assertCount(2, $emailsSentBeforeTheChange);
        $pageLinesBeforeTheChange = $this->readEmailDestinationLines($client);
        $this->assertStringNotContainsString('jamais', $pageLinesBeforeTheChange[0]);

        $this->replaceBackupEmailRecipientsEnvironmentValue('ops@example.com, new@example.com');
        self::ensureKernelShutdown();
        $clientWithTheNewRecipients = $this->createLoggedInAdministrationClient(keepKernelBetweenRequests: true);

        $this->assertSame($pageLinesBeforeTheChange, $this->readEmailDestinationLines($clientWithTheNewRecipients));
        $this->saveFleetZoomLevel($clientWithTheNewRecipients, '12');

        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(2, $backupFileNames);
        $newestBackupFileName = array_values(array_diff($backupFileNames, $firstBackupFileNames))[0];
        $emailsSentAfterTheChange = $this->listSentEmailRecipientsAndAttachments($clientWithTheNewRecipients);
        $this->assertEqualsCanonicalizing([['ops@example.com', $newestBackupFileName], ['new@example.com', $newestBackupFileName]], $emailsSentAfterTheChange);
        $allSentEmails = [...$emailsSentBeforeTheChange, ...$emailsSentAfterTheChange];
        $this->assertCount(4, array_unique(array_map(implode(...), $allSentEmails)));
        $this->assertSame([self::EMAIL_STATUS_FILE_KEY], array_keys($this->getStatusStore($clientWithTheNewRecipients)->findAll()));
    }

    public function testRemovingTheRefusedRecipientFromTheListRemovesTheWarningsOfTheBackupsPageBeforeTheNextSend(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients('ops@example.com, zz-typo@example.org');
        $this->getMailerTransport($client)->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $this->saveFleetZoomLevel($client);
        $this->assertSame(BackupDestinationFailure::RecipientRejected, $this->getStatusStore($client)->findAll()[self::EMAIL_STATUS_FILE_KEY]->lastFailure);

        $this->replaceBackupEmailRecipientsEnvironmentValue('ops@example.com');
        self::ensureKernelShutdown();
        $clientWithoutTheRefusedRecipient = $this->createLoggedInAdministrationClient(keepKernelBetweenRequests: true);

        $backupsCrawler = $clientWithoutTheRefusedRecipient->request('GET', '/admin/backups');
        self::assertResponseIsSuccessful();
        $this->assertCount(0, $backupsCrawler->filter('[data-backup-destination] p.warning'));
        $this->assertContains('Dernière erreur : aucune', $this->readEmailDestinationLines($clientWithoutTheRefusedRecipient));
    }

    /**
     * @return iterable<string, array{UnexpectedResponseException}>
     */
    public static function answerOfTheMailServerAboutNoRecipientProvider(): iterable
    {
        yield '421 at the greeting' => [new UnexpectedResponseException('Expected response code "220" but got code "421", with message "421 4.7.0 Too many connections".', 421)];
        yield '421 after MAIL FROM' => [new UnexpectedResponseException('Expected response code "250" but got code "421", with message "421 4.7.0 Rate limit".', 421)];
        yield '451 after MAIL FROM' => [new UnexpectedResponseException('Expected response code "250" but got code "451", with message "451 4.3.0 Try again later".', 451)];
        yield '553 after MAIL FROM' => [new UnexpectedResponseException('Expected response code "250" but got code "553", with message "553 5.7.1 Sender address rejected".', 553)];
        yield '450 after RCPT TO' => [new UnexpectedResponseException('Expected response code "250/251/252" but got code "450", with message "450 4.2.0 Greylisted".', 450)];
    }

    #[DataProvider('answerOfTheMailServerAboutNoRecipientProvider')]
    public function testAnAnswerOfTheMailServerAboutNoRecipientFailsTheWholeDestinationAndNamesNoRecipient(UnexpectedResponseException $mailServerAnswer): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients('ops@example.com, boss@example.com');
        $this->getMailerTransport($client)->failSendsWith($mailServerAnswer);

        $this->saveFleetZoomLevel($client);

        self::assertResponseStatusCodeSame(303);
        $emailDestinationStatus = $this->getStatusStore($client)->findAll()[self::EMAIL_STATUS_FILE_KEY];
        $this->assertSame(BackupDestinationFailure::MailRejected, $emailDestinationStatus->lastFailure);
        $this->assertSame([], $emailDestinationStatus->listRefusedRecipientAddresses());
        $backupsCrawler = $client->request('GET', '/admin/backups');
        $warnings = $backupsCrawler->filter('[data-backup-destination] p.warning')->each(static fn (Crawler $warning): string => $warning->text());
        $this->assertCount(1, $warnings);
        $this->assertStringEndsWith(BackupDestinationFailure::MailRejected->describeInFrench(), $warnings[0]);
        $this->assertStringNotContainsString('with message', (string) $client->getResponse()->getContent());
        $this->assertResponseHoldsNoMailerSetting($client);
    }

    public function testSeveralRefusedRecipientsAreNamedInOneLineOfTheBackupsPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients('a-typo@example.org, b-typo@example.org, ops@example.com');
        $refusal = new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550);
        $this->getMailerTransport($client)->refuseRecipient('a-typo@example.org', $refusal);
        $this->getMailerTransport($client)->refuseRecipient('b-typo@example.org', $refusal);

        $this->saveFleetZoomLevel($client);

        $backupsCrawler = $client->request('GET', '/admin/backups');
        $warnings = $backupsCrawler->filter('[data-backup-destination] p.warning')->each(static fn (Crawler $warning): string => $warning->text());
        $this->assertContains(
            'Destinataires refusés par le serveur d\'envoi : a-typo@example.org, b-typo@example.org. Corrigez les adresses dans GEOLOC_BACKUP_EMAIL_RECIPIENTS : une adresse de nouveau acceptée reçoit les sauvegardes manquées, une nouvelle adresse reçoit la plus récente.',
            $warnings,
        );
    }

    public function testTheTestButtonSendsOneTestEmailPerRecipientAndNamesTheRefusedOne(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients('ops@example.com, zz-typo@example.org');
        $this->getMailerTransport($client)->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));

        $redirectedCrawler = $this->clickTestButton($client);

        $this->assertSame(
            ['Test de la destination E-mail – ops@example.com, zz-typo@example.org. Destinataire refusé par le serveur d\'envoi : zz-typo@example.org. ' . BackupDestinationFailure::RecipientRejected->describeInFrench()],
            $this->readFlashMessages($redirectedCrawler, 'alert'),
        );
        $sentEmails = $this->getMailerTransport($client)->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertSame(['ops@example.com'], ProgrammableMailerTransport::listRecipientAddresses($sentEmails[0]));
        $this->assertSame([], $this->getStatusStore($client)->findAll());
    }

    public function testTheTestButtonSendsATestEmailWithoutAttachmentAndSaysSo(): void
    {
        $client = $this->createLoggedInAdministrationClientWithEmailRecipients();

        $redirectedCrawler = $this->clickTestButton($client);

        $this->assertSame(
            ['Test de la destination ' . self::EMAIL_DESTINATION_LABEL . '. L\'e-mail de test a été accepté par le serveur d\'envoi : vérifiez qu\'il est arrivé chez chaque destinataire, indésirables compris.'],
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
            ['Dernier envoi réussi : jamais', 'Dernière erreur : aucune'],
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

    private function saveFleetZoomLevel(KernelBrowser $client, string $zoomLevel = '15'): void
    {
        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $client->submit($crawler->selectButton('Enregistrer')->form(['map_settings[defaultZoomLevel]' => $zoomLevel]));
    }

    /**
     * @return list<string> the lines of the e-mail destination block of the "Sauvegardes" page
     */
    private function readEmailDestinationLines(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/admin/backups');

        return $crawler->filter('[data-backup-destination] p')->each(static fn (Crawler $line): string => $line->text());
    }

    /**
     * @return list<list<string>> the recipient and the attachment name of each e-mail the transport of this client accepted
     */
    private function listSentEmailRecipientsAndAttachments(KernelBrowser $client): array
    {
        return array_map(
            static fn (Email $email): array => [...ProgrammableMailerTransport::listRecipientAddresses($email), (string) $email->getAttachments()[0]->getFilename()],
            $this->getMailerTransport($client)->listSentEmails(),
        );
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

    private function assertTheOnlyDestinationWarningIsAnUnreachableMailServer(KernelBrowser $client): void
    {
        $backupsCrawler = $client->request('GET', '/admin/backups');
        $warnings = $backupsCrawler->filter('[data-backup-destination] p.warning')->each(static fn (Crawler $warning): string => $warning->text());
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('Dernière erreur : ', $warnings[0]);
        $this->assertStringEndsWith(BackupDestinationFailure::MailServerUnreachable->describeInFrench(), $warnings[0]);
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
