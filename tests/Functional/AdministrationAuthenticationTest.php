<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;

class AdministrationAuthenticationTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use TemporarySqliteDatabaseTrait;

    private const string ADMIN_PASSWORD = 'correct horse battery staple';

    private const string WRONG_PASSWORD_MESSAGE = 'Mot de passe incorrect.';

    private const string TOO_MANY_ATTEMPTS_MESSAGE = 'Trop de tentatives de connexion. Réessayez dans quelques minutes.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearLoginAttempts();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        $this->clearLoginAttempts();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function anonymousAdministrationRequestProvider(): iterable
    {
        yield 'GET /admin' => ['GET', '/admin'];
        yield 'GET /admin/unknown/page' => ['GET', '/admin/unknown/page'];
        yield 'GET /%61dmin' => ['GET', '/%61dmin'];
        yield 'POST /admin/' => ['POST', '/admin/'];
    }

    #[DataProvider('anonymousAdministrationRequestProvider')]
    public function testAnonymousRequestIsRedirectedToTheLoginPage(string $httpMethod, string $administrationPath): void
    {
        $client = $this->createAdministrationClient();

        $client->request($httpMethod, $administrationPath);

        self::assertResponseRedirects('/admin/login');
    }

    public function testUnknownPageAnswersNotFoundOnceLoggedIn(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request('GET', '/admin/unknown/page');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHasAdministrationSecurityHeaders($client);
    }

    public function testPostToAdminWithFinalSlashNeverReachesTheMapPage(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request('POST', '/admin/');

        self::assertResponseStatusCodeSame(404);
    }

    public function testCorrectPasswordOpensTheAdministration(): void
    {
        $client = $this->createAdministrationClient();

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        self::assertResponseRedirects('/admin');

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('nav[aria-label="Administration"] a[aria-current="page"]', 'Cartes');
        self::assertSelectorTextContains('nav[aria-label="Administration"]', 'Sauvegardes');
        self::assertSelectorTextContains('h1', 'Administration');
        self::assertResponseHasAdministrationSecurityHeaders($client);
    }

    public function testLoginPageLoadsTheAdministrationAssetsInsteadOfThePublicOnes(): void
    {
        $client = $this->createAdministrationClient();
        $crawler = $client->request('GET', '/admin/login');

        self::assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('link[rel="stylesheet"][href^="/assets/styles/admin-"]'));
        $this->assertCount(1, $crawler->filter('link[rel="modulepreload"][href^="/assets/admin-"]'));
        $this->assertCount(0, $crawler->filter('link[rel="stylesheet"][href^="/assets/styles/app-"]'));
        $this->assertStringContainsString("import 'admin';", $crawler->filter('script[type="module"]')->text());
    }

    public function testWrongPasswordIsRefusedWithoutGivingTheCause(): void
    {
        $client = $this->createAdministrationClient();

        $this->submitLoginForm($client, 'wrong password');
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', self::WRONG_PASSWORD_MESSAGE);
        $this->assertAdministrationIsClosed($client);
    }

    public function testSessionCookieIsHttpOnlyAndLaxAndNotSecureOverHttp(): void
    {
        $client = $this->createAdministrationClient();

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $sessionCookie = $this->getSingleResponseCookie($client);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_LAX, $sessionCookie->getSameSite());
        $this->assertFalse($sessionCookie->isSecure());
    }

    /**
     * The test session storage ignores "auto": only the native storage turns it into Secure on HTTPS requests.
     */
    public function testSessionCookieIsSecureOnHttpsRequests(): void
    {
        self::bootKernel();

        $sessionStorageOptions = static::getContainer()->getParameter('session.storage.options');

        $this->assertIsArray($sessionStorageOptions);
        $this->assertSame('auto', $sessionStorageOptions['cookie_secure']);
    }

    public function testLoginWithAnInvalidCsrfTokenIsRefused(): void
    {
        $client = $this->createAdministrationClient();
        $client->request('GET', '/admin/login');

        $client->request('POST', '/admin/login', [
            '_username' => 'admin',
            '_password' => self::ADMIN_PASSWORD,
            '_csrf_token' => 'invalid',
        ]);
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Votre session a expiré. Rechargez la page et réessayez.');
        $this->assertAdministrationIsClosed($client);
    }

    public function testLogoutWithAnInvalidCsrfTokenKeepsTheSession(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request('POST', '/admin/logout', ['_csrf_token' => 'invalid']);

        $this->assertAdministrationIsOpen($client);
    }

    public function testLogoutThroughGetKeepsTheSession(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request('GET', '/admin/logout');

        $this->assertAdministrationIsOpen($client);
    }

    public function testLogoutFormOfTheLayoutClosesTheSession(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $client->followRedirect();

        $client->submitForm('Déconnexion');
        self::assertResponseRedirects('/admin/login');

        $this->assertAdministrationIsClosed($client);
    }

    public function testLoginIsBlockedAfterFiveWrongPasswords(): void
    {
        $client = $this->createAdministrationClient();
        for ($attemptNumber = 1; $attemptNumber <= 5; ++$attemptNumber) {
            $this->submitLoginForm($client, 'wrong password ' . $attemptNumber);
        }

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', self::TOO_MANY_ATTEMPTS_MESSAGE);
        $this->assertAdministrationIsClosed($client);
    }

    public function testLoginIsBlockedAfterFiveWrongPasswordsWhateverTheUsername(): void
    {
        $client = $this->createAdministrationClient();
        for ($attemptNumber = 1; $attemptNumber <= 5; ++$attemptNumber) {
            $client->request('GET', '/admin/login');
            $client->submitForm('Se connecter', ['_username' => 'username ' . $attemptNumber, '_password' => 'wrong password']);
        }

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', self::TOO_MANY_ATTEMPTS_MESSAGE);
        $this->assertAdministrationIsClosed($client);
    }

    /**
     * Any third-party page can make the browser of the administrator send such requests, without cookie nor token.
     */
    public function testRequestsRefusedForTheirCsrfTokenCostNoLoginAttempt(): void
    {
        $client = $this->createAdministrationClient();
        for ($requestNumber = 1; $requestNumber <= 5; ++$requestNumber) {
            $client->getCookieJar()->clear();
            $client->request('POST', '/admin/login', ['_username' => 'admin', '_password' => 'wrong password']);
            self::assertResponseRedirects('/admin/login');
        }

        $client->getCookieJar()->clear();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        self::assertResponseRedirects('/admin');
        $this->assertAdministrationIsOpen($client);
    }

    public function testAdminPathServesTheAdministrationEvenWithAStoredMapNamedAdmin(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([
            ['mapName' => 'admin', 'objects' => [['name' => 'Sandbox car', 'enable_sandbox' => true]]],
        ]);
        self::ensureKernelShutdown();
        $client = static::createClient();

        $client->request('GET', '/admin');

        self::assertResponseRedirects('/admin/login');
    }

    private function createAdministrationClient(): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());

        return static::createClient();
    }

    private static function hashAdminPassword(): string
    {
        return password_hash(self::ADMIN_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    private function submitLoginForm(KernelBrowser $client, string $password): void
    {
        $client->request('GET', '/admin/login');
        $client->submitForm('Se connecter', ['_password' => $password]);
    }

    private function getSingleResponseCookie(KernelBrowser $client): Cookie
    {
        $responseCookies = $client->getResponse()->headers->getCookies();
        $this->assertCount(1, $responseCookies);

        return $responseCookies[0];
    }

    private function assertAdministrationIsOpen(KernelBrowser $client): void
    {
        $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
    }

    private function assertAdministrationIsClosed(KernelBrowser $client): void
    {
        $client->request('GET', '/admin');

        self::assertResponseRedirects('/admin/login');
    }

    private function clearLoginAttempts(): void
    {
        $rateLimiterPool = static::getContainer()->get('cache.rate_limiter');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();
    }
}
