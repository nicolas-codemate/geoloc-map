<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\EncryptionKeySetupRequirement;
use App\Model\AdministrationSetupRequirements;
use App\Model\PendingAdministrationSetup;
use App\Security\AdministrationSetupSession;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\AdministrationSetupClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;

class AdministrationSetupGateTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use AdministrationSetupClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SETUP_PATH = '/admin/setup';

    private const string KEY_NOT_IN_USE = 'qsOtqcKsJ16aF-aRxXD7qZ9_1twHxbwf8n6UYbQINXM';

    private const string MADE_UP_SESSION_ID = 'madeupsessionid0123456789abcdef';

    private const array HTTPS_FORWARDED_BY_AN_UNTRUSTED_PROXY_SERVER_PARAMETERS = [
        'REMOTE_ADDR' => '192.0.2.10',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_PORT' => '443',
    ];

    private const string KEY_NOT_SAVED_SENTENCE = "La clé de chiffrement affichée dans ce navigateur n'a pas été enregistrée";

    private string $testSuiteEncryptionKey;

    private TestHandler $requestLogHandler;

    protected function setUp(): void
    {
        $testSuiteEncryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'] ?? null;
        $this->assertIsString($testSuiteEncryptionKey);
        $this->testSuiteEncryptionKey = $testSuiteEncryptionKey;
    }

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testWithoutTokenTheSetupPageAnswersNotFoundWithoutSession(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->generateSetupToken();

        foreach ([self::SETUP_PATH, '/%61dmin/setup', self::SETUP_PATH . '?token=', self::SETUP_PATH . '?token[]=x'] as $setupPath) {
            foreach (['GET', 'POST'] as $httpMethod) {
                $client->request($httpMethod, $setupPath);

                self::assertResponseStatusCodeSame(404, $httpMethod . ' ' . $setupPath);
                self::assertResponseNotHasHeader('Set-Cookie');
            }
        }
    }

    public function testMadeUpSessionCookieMakesTheSetupPageAnswerLikeAnyOtherMissingAdministrationPage(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->generateSetupToken();
        $sessionCookieName = $this->getSessionCookieName();

        foreach (['/admin/login', self::SETUP_PATH, self::SETUP_PATH . '?token=wrong'] as $administrationPath) {
            $client->getCookieJar()->clear();
            $client->getCookieJar()->set(new Cookie($sessionCookieName, self::MADE_UP_SESSION_ID, null, '/', 'localhost', true));

            $client->request('GET', $administrationPath);

            self::assertResponseStatusCodeSame(404, $administrationPath);
            self::assertResponseNotHasHeader('Set-Cookie', $administrationPath);
            self::assertResponseNotHasHeader('Expires', $administrationPath);
            $session = $client->getRequest()->getSession();
            $this->assertInstanceOf(Session::class, $session);
            $this->assertSame(0, $session->getUsageIndex(), $administrationPath);
        }
    }

    public function testWrongTokenAnswersNotFoundWithoutSession(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();

        $client->request('GET', self::SETUP_PATH . '?token=' . $setupToken . 'x');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');
    }

    public function testWithoutGeneratedTokenAnyTokenAnswersNotFound(): void
    {
        $client = $this->createNotConfiguredClient();

        $client->request('GET', self::SETUP_PATH . '?token=anything');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');
    }

    public function testValidTokenOverHttpsBecomesASessionProofAndOpensThePage(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();
        $this->listenToRequestAndAdministrationLogs();

        $client->request('GET', self::SETUP_PATH . '?token=' . $setupToken);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', self::SETUP_PATH);
        $sessionCookie = $client->getResponse()->headers->getCookies()[0] ?? null;
        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isSecure());
        self::assertResponseHasAdministrationSecurityHeaders($client);

        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', "Configuration de l'administration");
        $this->assertStringNotContainsString($setupToken, (string) $client->getResponse()->getContent());

        $client->request('POST', self::SETUP_PATH);
        self::assertResponseIsSuccessful();

        $this->assertNoLogRecordHolds($setupToken);
    }

    public function testEncodedPathIsTheSetupPage(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();

        $client->request('GET', '/%61dmin/setup?token=' . $setupToken);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', self::SETUP_PATH);
    }

    public function testValidTokenAlsoOpensTheSetupWhenOnlyThePasswordHashIsMissing(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->writeEncryptionKeyFile($this->testSuiteEncryptionKey . "\n");

        $this->openSetupPage($client, $this->generateSetupToken());

        self::assertResponseIsSuccessful();
    }

    public function testKeyVariableWithoutPasswordHashKeepsTheSetupPageAndTheAdministrationNotFound(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue('');
        $client = static::createClient();
        $client->disableReboot();
        $this->createDatabaseSchema($client->getKernel());
        $setupToken = $this->generateSetupToken();

        foreach ([self::SETUP_PATH . '?token=' . $setupToken, self::SETUP_PATH, '/admin/login', '/admin'] as $administrationPath) {
            $client->request('GET', $administrationPath);

            self::assertResponseStatusCodeSame(404, $administrationPath);
            self::assertResponseNotHasHeader('Set-Cookie');
        }
    }

    public function testProofHolderOfAPreviousStartAnswersNotFoundOnceTheKeyVariableIsSetWithoutPasswordHash(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client, $this->generateSetupToken());
        self::assertResponseIsSuccessful();

        $this->replaceEncryptionKeyEnvironmentValue($this->testSuiteEncryptionKey);
        $client->enableReboot();

        foreach ([self::SETUP_PATH, '/admin/login'] as $administrationPath) {
            $client->request('GET', $administrationPath);

            self::assertResponseStatusCodeSame(404, $administrationPath);
            self::assertResponseNotHasHeader('Set-Cookie', $administrationPath);
        }

        $sessionAfterTheRequests = $client->getSession();
        $this->assertInstanceOf(FlashBagAwareSessionInterface::class, $sessionAfterTheRequests);
        $this->assertSame([], $sessionAfterTheRequests->getFlashBag()->peekAll());
    }

    public function testValidTokenOverHttpDisablesTheTokenWithoutSession(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();
        $this->listenToRequestAndAdministrationLogs();

        $client->request('GET', 'http://localhost' . self::SETUP_PATH . '?token=' . $setupToken);

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('h1', 'Adresse de configuration désactivée');
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertResponseHasAdministrationSecurityHeaders($client);
        $this->assertFileDoesNotExist($this->getSetupTokenHashFilePath());
        $this->assertTrue($this->administrationLogHandler->hasWarningThatContains('the setup address was opened over HTTP, so it is disabled'));
        $this->assertNoLogRecordHolds($setupToken);

        $client->request('GET', self::SETUP_PATH . '?token=' . $setupToken);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');
    }

    public function testTokenFileThatCannotBeDeletedOverHttpIsLoggedWithItsCause(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->makeSetupTokenFileImpossibleToDelete();
        $setupToken = $this->generateSetupToken();
        $this->listenToRequestAndAdministrationLogs();

        $client->request('GET', 'http://localhost' . self::SETUP_PATH . '?token=' . $setupToken);

        self::assertResponseStatusCodeSame(403);
        $this->assertTrue($this->administrationLogHandler->hasErrorThatContains('its token file cannot be deleted (Symfony\Component\Filesystem\Exception\IOException). Serve the application over HTTPS'));
        $this->assertNoLogRecordHolds($setupToken);
    }

    public function testValidTokenForwardedByAnUntrustedProxyTellsToSetTrustedProxies(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();
        $this->listenToRequestAndAdministrationLogs();

        $client->request('GET', 'http://localhost' . self::SETUP_PATH . '?token=' . $setupToken, server: self::HTTPS_FORWARDED_BY_AN_UNTRUSTED_PROXY_SERVER_PARAMETERS);

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('main', 'proxy inverse');
        self::assertSelectorTextContains('main', 'TRUSTED_PROXIES');
        $this->assertTrue($this->administrationLogHandler->hasWarningThatContains('behind a reverse proxy that handles HTTPS, set TRUSTED_PROXIES'));
    }

    public function testWrongTokenOverHttpAnswersNotFoundAndKeepsTheToken(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();

        $client->request('GET', 'http://localhost' . self::SETUP_PATH . '?token=wrong');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');
        $this->assertFileExists($this->getSetupTokenHashFilePath());

        $this->openSetupPage($client, $setupToken);
        self::assertResponseIsSuccessful();
    }

    public function testSessionProofIsNotReadOverHttp(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client, $this->generateSetupToken());
        self::assertResponseIsSuccessful();

        $client->request('GET', 'http://localhost' . self::SETUP_PATH);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');
    }

    public function testProofCookieOfAnotherSessionAnswersNotFound(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();
        $this->openSetupPage($client, $setupToken);
        self::assertResponseIsSuccessful();
        $proofCookieOfTheFirstSession = $this->getProofCookie($client);

        $client->getCookieJar()->clear();
        $this->openSetupPage($client, $setupToken);
        self::assertResponseIsSuccessful();
        $this->assertNotSame($proofCookieOfTheFirstSession->getValue(), $this->getProofCookie($client)->getValue());
        $client->getCookieJar()->set($proofCookieOfTheFirstSession);

        $client->request('GET', self::SETUP_PATH);

        self::assertResponseStatusCodeSame(404);
    }

    public function testProofOfAPreviousTokenAnswersNotFound(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client, $this->generateSetupToken());
        self::assertResponseIsSuccessful();

        $this->generateSetupToken();
        $client->request('GET', self::SETUP_PATH);

        self::assertResponseStatusCodeSame(404);
    }

    public function testJsonModeAnswersNotFoundWithoutCreatingTheDataDirectory(): void
    {
        $temporaryDataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($temporaryDataDirectory);
        $client = static::createClient();

        $client->request('GET', self::SETUP_PATH . '?token=anything');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');

        $client->request('GET', 'http://localhost' . self::SETUP_PATH . '?token=anything');
        self::assertResponseStatusCodeSame(404);

        $this->assertDirectoryDoesNotExist($temporaryDataDirectory);
    }

    public function testJsonModeWithAnEmptyDataDirectoryVariableServesTheSetupPathAndTheMaps(): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', '');
        $client = static::createClient();

        $client->request('GET', self::SETUP_PATH . '?token=anything');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
    }

    public function testConfiguredInstallationAnswersNotFoundWithoutSession(): void
    {
        $client = $this->createNotConfiguredClient();
        $setupToken = $this->generateSetupToken();
        $this->writeEncryptionKeyFile($this->testSuiteEncryptionKey . "\n");
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        foreach ([self::SETUP_PATH, self::SETUP_PATH . '?token=' . $setupToken, 'http://localhost' . self::SETUP_PATH . '?token=' . $setupToken] as $setupUri) {
            $client->request('GET', $setupUri);

            self::assertResponseStatusCodeSame(404, $setupUri);
            self::assertResponseNotHasHeader('Set-Cookie');
        }

        $this->assertFileExists($this->getSetupTokenHashFilePath());
    }

    public function testProofHolderOfASetupCompletedElsewhereIsToldItsKeyWasNotSaved(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client, $this->generateSetupToken());
        self::assertResponseIsSuccessful();
        $this->storePendingSetupWithGeneratedKey($client, self::KEY_NOT_IN_USE);

        $this->completeSetupElsewhere();
        $client->request('GET', self::SETUP_PATH);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', '/admin/login');
        $sessionAfterTheRedirect = $client->getSession();
        $this->assertNotNull($sessionAfterTheRedirect);
        $this->assertFalse($sessionAfterTheRedirect->has(AdministrationSetupSession::PENDING_SETUP_ATTRIBUTE_NAME));
        $this->assertFalse($sessionAfterTheRedirect->has(AdministrationSetupSession::PROOF_ATTRIBUTE_NAME));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-flash-type="warning"]', 'La configuration a été terminée ailleurs');
        self::assertSelectorTextContains('[data-flash-type="warning"]', self::KEY_NOT_SAVED_SENTENCE);

        $client->request('GET', self::SETUP_PATH);
        self::assertResponseStatusCodeSame(404);
    }

    public function testProofHolderWhoseGeneratedKeyWasSavedIsNotToldItWasLost(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client, $this->generateSetupToken());
        self::assertResponseIsSuccessful();
        $this->storePendingSetupWithGeneratedKey($client, $this->testSuiteEncryptionKey);

        $this->completeSetupElsewhere();
        $client->request('GET', self::SETUP_PATH);

        self::assertResponseRedirects('/admin/login', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('[data-flash-type="warning"]', 'La configuration a été terminée ailleurs');
        $this->assertStringNotContainsString(self::KEY_NOT_SAVED_SENTENCE, (string) $client->getResponse()->getContent());
    }

    public function testProofHolderOverHttpOfACompletedSetupAnswersNotFound(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client, $this->generateSetupToken());
        self::assertResponseIsSuccessful();

        $this->completeSetupElsewhere();
        $this->sendSessionAndProofCookiesOverHttpToo($client);
        $client->request('GET', 'http://localhost' . self::SETUP_PATH);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');
        $session = $client->getRequest()->getSession();
        $this->assertInstanceOf(Session::class, $session);
        $this->assertSame(0, $session->getUsageIndex());
    }

    public function testMadeUpSessionCookieOnTheSetupPageOfAConfiguredInstallationStartsNoSession(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->completeSetupElsewhere();
        $client->getCookieJar()->set(new Cookie($this->getSessionCookieName(), self::MADE_UP_SESSION_ID, null, '/', 'localhost', true));

        $client->request('GET', self::SETUP_PATH);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertResponseNotHasHeader('Expires');
    }

    public function testOtherAdministrationPathsStillAnswerNotFoundWhileTheSetupIsOpen(): void
    {
        $client = $this->createNotConfiguredClient();
        $this->openSetupPage($client, $this->generateSetupToken());
        self::assertResponseIsSuccessful();

        foreach (['/admin', '/admin/', '/admin/login', '/admin/setup/', '/admin/setupx', '/admin/unknown'] as $administrationPath) {
            $client->request('GET', $administrationPath);

            self::assertResponseStatusCodeSame(404, $administrationPath);
        }
    }

    private function generateSetupToken(): string
    {
        return $this->getAdministrationSetupToken()->generate();
    }

    private function openSetupPage(KernelBrowser $client, string $setupToken): void
    {
        $client->request('GET', self::SETUP_PATH . '?token=' . $setupToken);
        self::assertResponseRedirects(self::SETUP_PATH, 303);
        $client->followRedirect();
    }

    private function completeSetupElsewhere(): void
    {
        $this->writeEncryptionKeyFile($this->testSuiteEncryptionKey . "\n");
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
    }

    private function storePendingSetupWithGeneratedKey(KernelBrowser $client, string $generatedEncodedEncryptionKey): void
    {
        $session = $client->getSession();
        $this->assertNotNull($session);
        $session->set(AdministrationSetupSession::PENDING_SETUP_ATTRIBUTE_NAME, new PendingAdministrationSetup(
            new AdministrationSetupRequirements(EncryptionKeySetupRequirement::GenerateNew, asksPassword: true),
            $generatedEncodedEncryptionKey,
        ));
        $session->save();
    }

    private function getProofCookie(KernelBrowser $client): Cookie
    {
        $proofCookie = $client->getCookieJar()->get(AdministrationSetupSession::PROOF_COOKIE_NAME, self::SETUP_PATH);
        $this->assertNotNull($proofCookie);

        return $proofCookie;
    }

    /**
     * Behind a proxy that handles HTTPS while TRUSTED_PROXIES is not set, the browser sends its Secure cookies and the
     * request reaches the application over HTTP. The cookie jar never sends a Secure cookie over HTTP.
     */
    private function sendSessionAndProofCookiesOverHttpToo(KernelBrowser $client): void
    {
        $cookieJar = $client->getCookieJar();
        foreach ([$this->getSessionCookieName() => '/', AdministrationSetupSession::PROOF_COOKIE_NAME => self::SETUP_PATH] as $cookieName => $cookiePath) {
            $secureCookie = $cookieJar->get($cookieName, $cookiePath);
            $this->assertNotNull($secureCookie, $cookieName);
            $cookieJar->set(new Cookie($cookieName, $secureCookie->getValue(), null, $secureCookie->getPath(), $secureCookie->getDomain(), false));
        }
    }

    private function getSessionCookieName(): string
    {
        $sessionFactory = static::getContainer()->get('session.factory');
        $this->assertInstanceOf(SessionFactoryInterface::class, $sessionFactory);

        return $sessionFactory->createSession()->getName();
    }

    private function listenToRequestAndAdministrationLogs(): void
    {
        $this->listenToAdministrationLogs();

        $requestLogger = static::getContainer()->get('monolog.logger.request');
        $this->assertInstanceOf(Logger::class, $requestLogger);
        $this->requestLogHandler = new TestHandler();
        $requestLogger->pushHandler($this->requestLogHandler);
    }

    private function assertNoLogRecordHolds(string $setupToken): void
    {
        $logRecords = [...$this->requestLogHandler->getRecords(), ...$this->administrationLogHandler->getRecords()];
        $this->assertNotSame([], $logRecords);

        foreach ($logRecords as $logRecord) {
            $this->assertInstanceOf(LogRecord::class, $logRecord);
            $this->assertStringNotContainsString($setupToken, $logRecord->message . json_encode($logRecord->context, JSON_THROW_ON_ERROR));
        }
    }
}
