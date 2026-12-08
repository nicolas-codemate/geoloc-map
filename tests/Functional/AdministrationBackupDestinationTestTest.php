<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\BackupDestinationFailure;
use App\Form\ExpiredFormMessage;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;

class AdministrationBackupDestinationTestTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SFTP_USER_NAME = 'sftp-operator-5e19';
    private const string SFTP_PASSWORD = 'Sftp-Password-Test-Button-3b8d';
    private const string S3_ACCESS_KEY_ID = 'AKIATESTBUTTON';
    private const string S3_SECRET_ACCESS_KEY = 'S3-Secret-Test-Button-6a1f';

    private const string SFTP_DESTINATION_DSN = 'sftp://' . self::SFTP_USER_NAME . ':' . self::SFTP_PASSWORD . '@backup.example.com/srv/geoloc';
    private const string S3_DESTINATION_DSN = 's3://' . self::S3_ACCESS_KEY_ID . ':' . self::S3_SECRET_ACCESS_KEY . '@geoloc-backups/production?region=eu-west-3';
    private const string BOTH_DESTINATION_DSNS = self::SFTP_DESTINATION_DSN . ' ' . self::S3_DESTINATION_DSN;

    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';
    private const string S3_DESTINATION = 's3://s3.eu-west-3.amazonaws.com/geoloc-backups/production';

    private const string SFTP_DESTINATION_LABEL = 'SFTP – backup.example.com:22 – /srv/geoloc';
    private const string S3_DESTINATION_LABEL = 'Stockage S3 – s3.eu-west-3.amazonaws.com – /geoloc-backups/production';

    private const string SUCCESS_TEXT = 'La destination répond : un fichier témoin a été écrit, listé puis supprimé.';

    private const string TEST_BUTTON_LABEL = 'Tester la destination';

    private const string TEST_PATH_OF_THE_FIRST_DESTINATION = '/admin/backups/destinations/1/test';

    private const array DELIVERY_VAN_MAP = ['mapName' => 'delivery_van'];

    /** @var array<string, int> */
    private array $probeWriteCountsByDescribedDestination = [];

    protected function setUp(): void
    {
        $this->probeWriteCountsByDescribedDestination = [];
    }

    protected function tearDown(): void
    {
        $rateLimiterPool = static::getContainer()->get('cache.rate_limiter');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testEachDestinationShowsItsTestButton(): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::BOTH_DESTINATION_DSNS);

        $crawler = $client->request('GET', '/admin/backups');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            [
                ['/admin/backups/destinations/1/test', 'Tester la destination ' . self::SFTP_DESTINATION_LABEL],
                ['/admin/backups/destinations/2/test', 'Tester la destination ' . self::S3_DESTINATION_LABEL],
            ],
            $crawler->filter('[data-backup-destination] form')->each(static fn (Crawler $form): array => [
                (string) $form->attr('action'),
                $form->filter('button')->text(),
            ]),
        );
    }

    public function testSuccessfulTestNamesTheDestinationAndLeavesNoFile(): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::BOTH_DESTINATION_DSNS);

        $redirectedCrawler = $this->clickTestButtonOfDestination($client, 2);

        $this->assertSame(['Test de la destination ' . self::S3_DESTINATION_LABEL . '. ' . self::SUCCESS_TEXT], $this->readFlashMessages($redirectedCrawler, 'status'));
        $this->assertSame([], $this->readFlashMessages($redirectedCrawler, 'alert'));
        $this->assertSame(1, $this->probeWriteCountsByDescribedDestination[self::S3_DESTINATION] ?? 0);
        $this->assertArrayNotHasKey(self::SFTP_DESTINATION, $this->probeWriteCountsByDescribedDestination);
        $this->assertSame([], $this->getAdapterFactory($client)->listStoredFileNames(self::S3_DESTINATION));
        $this->assertResponseHoldsNoDestinationCredential($client);
    }

    /**
     * @return iterable<string, array{Throwable, BackupDestinationFailure}>
     */
    public static function connectionFailureProvider(): iterable
    {
        yield 'unreachable host' => [UnableToConnectToSftpHost::atHostname('backup.example.com'), BackupDestinationFailure::Unreachable];
        yield 'authentication refused' => [UnableToAuthenticate::withPassword(), BackupDestinationFailure::AuthenticationRefused];
    }

    #[DataProvider('connectionFailureProvider')]
    public function testFailedTestShowsItsCauseInFrench(Throwable $connectionFailure, BackupDestinationFailure $expectedFailure): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::BOTH_DESTINATION_DSNS);
        $this->getAdapterFactory($client)->failConnectionsTo(self::SFTP_DESTINATION, $connectionFailure);

        $redirectedCrawler = $this->clickTestButtonOfDestination($client, 1);

        $this->assertSame(['Test de la destination ' . self::SFTP_DESTINATION_LABEL . '. ' . $expectedFailure->describeInFrench()], $this->readFlashMessages($redirectedCrawler, 'alert'));
        $this->assertSame([], $this->readFlashMessages($redirectedCrawler, 'status'));
        $this->assertResponseHoldsNoDestinationCredential($client);
    }

    public function testFailedTestDoesNotChangeTheLastSendOfTheDestination(): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::SFTP_DESTINATION_DSN);
        $this->getAdapterFactory($client)->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));

        $redirectedCrawler = $this->clickTestButtonOfDestination($client, 1);

        $this->assertSame(
            ['Dernier envoi réussi : jamais', 'Dernière erreur : aucune'],
            $redirectedCrawler->filter('[data-backup-destination] p')->each(static fn (Crawler $line): string => $line->text()),
        );
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refusedTokenProvider(): iterable
    {
        yield 'no token' => [[]];
        yield 'forged token' => [['_token' => 'forged']];
    }

    /**
     * @param array<string, string> $postedParameters
     */
    #[DataProvider('refusedTokenProvider')]
    public function testTestWithoutAValidTokenIsRefusedAndWritesNothing(array $postedParameters): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::SFTP_DESTINATION_DSN);

        $client->request('POST', self::TEST_PATH_OF_THE_FIRST_DESTINATION, $postedParameters);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->probeWriteCountsByDescribedDestination);
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame([ExpiredFormMessage::TEXT], $this->readFlashMessages($redirectedCrawler, 'alert'));
    }

    public function testTokenOfAnotherDestinationIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::BOTH_DESTINATION_DSNS);
        $crawler = $client->request('GET', '/admin/backups');
        $tokenOfTheSecondDestination = (string) $crawler->filter('[data-backup-destination]')->eq(1)->filter('input[name="_token"]')->attr('value');

        $client->request('POST', self::TEST_PATH_OF_THE_FIRST_DESTINATION, ['_token' => $tokenOfTheSecondDestination]);

        self::assertResponseRedirects('/admin/backups');
        $this->assertSame([], $this->probeWriteCountsByDescribedDestination);
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame([ExpiredFormMessage::TEXT], $this->readFlashMessages($redirectedCrawler, 'alert'));
    }

    public function testDestinationRemovedFromTheConfigurationAnswersNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::BOTH_DESTINATION_DSNS);
        $crawler = $client->request('GET', '/admin/backups');
        $testForm = $crawler->filter('[data-backup-destination]')->eq(1)->selectButton(self::TEST_BUTTON_LABEL)->form();

        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN);
        $client->getKernel()->shutdown();
        $client->submit($testForm);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function positionOutsideTheRouteProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'leading zero' => ['01'];
        yield 'four digits' => ['1000'];
        yield 'not a number' => ['first'];
    }

    #[DataProvider('positionOutsideTheRouteProvider')]
    public function testPositionOutsideTheRouteAnswersNotFound(string $position): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::SFTP_DESTINATION_DSN);

        $client->request('POST', '/admin/backups/destinations/' . $position . '/test');

        self::assertResponseStatusCodeSame(404);
    }

    public function testGetRequestAnswersNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::SFTP_DESTINATION_DSN);

        $client->request('GET', self::TEST_PATH_OF_THE_FIRST_DESTINATION);

        self::assertResponseStatusCodeSame(404);
        $this->assertSame([], $this->probeWriteCountsByDescribedDestination);
    }

    public function testSixthTestInAMinuteIsRefusedWhateverTheDestination(): void
    {
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::BOTH_DESTINATION_DSNS);

        for ($testNumber = 1; $testNumber <= 5; ++$testNumber) {
            $redirectedCrawler = $this->clickTestButtonOfDestination($client, 1);
            $this->assertCount(1, $this->readFlashMessages($redirectedCrawler, 'status'));
        }
        $refusedCrawler = $this->clickTestButtonOfDestination($client, 2);

        $refusalMessages = $this->readFlashMessages($refusedCrawler, 'alert');
        $this->assertCount(1, $refusalMessages);
        $this->assertMatchesRegularExpression('/^Trop de tests en une minute\. Réessayez dans \d+ secondes?\.$/', $refusalMessages[0]);
        $this->assertSame([self::SFTP_DESTINATION => 5], $this->probeWriteCountsByDescribedDestination);
    }

    public function testRefusalGivesADelayWithinTheMinuteWhateverTheApplicationClock(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithDestinations(self::BOTH_DESTINATION_DSNS);

        for ($testNumber = 1; $testNumber <= 5; ++$testNumber) {
            $this->clickTestButtonOfDestination($client, 1);
        }
        $refusedCrawler = $this->clickTestButtonOfDestination($client, 2);

        $refusalMessages = $this->readFlashMessages($refusedCrawler, 'alert');
        $this->assertCount(1, $refusalMessages);
        // The limiter rounds its retry date up to the next second, so a one-minute window can announce 61 seconds.
        $this->assertMatchesRegularExpression('/^Trop de tests en une minute\. Réessayez dans ([1-9]|[1-5]\d|6[01]) secondes?\.$/', $refusalMessages[0]);
    }

    public function testAnonymousVisitorIsSentToTheLoginPage(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN);
        $client = static::createClient();

        $client->request('POST', self::TEST_PATH_OF_THE_FIRST_DESTINATION);

        self::assertResponseRedirects('/admin/login');
    }

    public function testJsonModeAnswersNotFound(): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->replaceBackupDestinationsEnvironmentValue(self::SFTP_DESTINATION_DSN);
        $client = static::createClient();

        $client->request('POST', self::TEST_PATH_OF_THE_FIRST_DESTINATION);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return Crawler the "Sauvegardes" page the test redirects to
     */
    private function clickTestButtonOfDestination(KernelBrowser $client, int $position): Crawler
    {
        $crawler = $client->request('GET', '/admin/backups');
        $testForm = $crawler->filter('[data-backup-destination]')->eq($position - 1)->selectButton(self::TEST_BUTTON_LABEL)->form();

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

    private function assertResponseHoldsNoDestinationCredential(KernelBrowser $client): void
    {
        $responseContent = (string) $client->getResponse()->getContent();

        foreach ([self::SFTP_USER_NAME, self::SFTP_PASSWORD, self::S3_ACCESS_KEY_ID, self::S3_SECRET_ACCESS_KEY] as $destinationCredential) {
            $this->assertStringNotContainsString($destinationCredential, $responseContent);
        }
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
    private function createLoggedInAdministrationClientWithDestinations(string $backupDestinations): KernelBrowser
    {
        $client = $this->createLoggedInAdministrationClientWithMaps(
            [self::DELIVERY_VAN_MAP],
            fn () => $this->replaceBackupDestinationsEnvironmentValue($backupDestinations),
            keepKernelBetweenRequests: true,
        );

        foreach ([self::SFTP_DESTINATION, self::S3_DESTINATION] as $describedDestination) {
            $this->getAdapterFactory($client)->runBeforeEachWrite($describedDestination, function () use ($describedDestination): void {
                $this->probeWriteCountsByDescribedDestination[$describedDestination] = ($this->probeWriteCountsByDescribedDestination[$describedDestination] ?? 0) + 1;
            });
        }

        return $client;
    }
}
