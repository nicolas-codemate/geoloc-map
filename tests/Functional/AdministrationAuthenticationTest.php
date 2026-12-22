<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Form\ExpiredFormMessage;
use App\Security\AdministrationLoginEntryPoint;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class AdministrationAuthenticationTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use TemporarySqliteDatabaseTrait;

    private const string WRONG_PASSWORD_MESSAGE = 'Mot de passe incorrect.';

    private const string TOO_MANY_ATTEMPTS_MESSAGE = 'Trop de tentatives de connexion. Réessayez dans quelques minutes.';

    private const string PROXY_ADDRESS = '192.0.2.10';

    private const array FORWARDED_HTTPS_SERVER_PARAMETERS = [
        'REMOTE_ADDR' => self::PROXY_ADDRESS,
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_PORT' => '443',
    ];

    /**
     * A form sent by Turbo names text/html, like a form sent by the browser itself; a fetch() of the browser accepts anything.
     */
    private const string TURBO_FORM_ACCEPT_HEADER = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';

    private const array BACKGROUND_REQUEST_SERVER_PARAMETERS = [
        'HTTP_ACCEPT' => '*/*',
        'HTTP_REFERER' => 'https://localhost/admin/maps/fleet/objects/1/edit',
    ];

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
        self::assertSelectorTextContains('h1', 'Cartes');
        self::assertSelectorExists('[data-geoloc-objects-import-proposal]');
        self::assertSame('/admin', $client->getCrawler()->filter('nav[aria-label="Administration"] a.app-name')->attr('href'));
        self::assertSelectorNotExists('nav[aria-label="Administration"] a.app-name[aria-current]');
        self::assertResponseHasAdministrationSecurityHeaders($client);
    }

    public function testLoginPageRedirectsToTheMapsWhenTheSessionIsOpen(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request('GET', '/admin/login');

        self::assertResponseRedirects('/admin');
    }

    /**
     * Logging in from a second tab invalidates the token of a login form opened before, so sending that form is refused.
     */
    public function testLoginFormOfAnOlderTabSentWithAnOpenSessionLeavesNoErrorForALaterLoginPage(): void
    {
        $client = $this->createAdministrationClient();
        $olderTabLoginForm = $client->request('GET', '/admin/login')->selectButton('Se connecter')->form(['_password' => 'wrong password']);
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->submit($olderTabLoginForm);
        self::assertResponseRedirects('/admin/login');
        $client->followRedirect();
        self::assertResponseRedirects('/admin');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertFalse($client->getRequest()->getSession()->has(SecurityRequestAttributes::AUTHENTICATION_ERROR));

        $this->replaceAdminPasswordHashEnvironmentValue(password_hash('another password', PASSWORD_BCRYPT, ['cost' => 4]));
        $client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/login');
        $client->followRedirect();
        self::assertSelectorTextSame('h1', 'Connexion à l\'administration');
        self::assertSelectorNotExists('[role="alert"]');
    }

    public function testLoginPageOffersToShowThePassword(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('GET', '/admin/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('button[data-password-visibility-toggle]', 'Afficher le mot de passe');
        $toggleButton = $client->getCrawler()->filter('button[data-password-visibility-toggle]');
        self::assertSame('false', $toggleButton->attr('aria-pressed'));
        self::assertSame('password', $toggleButton->attr('aria-controls'));
    }

    public function testPagesNameTheProductInTheTitleAndDeclareAnIcon(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('GET', '/admin/login');
        self::assertPageTitleSame('Connexion à l\'administration — geoloc-map');
        self::assertSelectorExists('link[rel="icon"][type="image/svg+xml"]');

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertPageTitleSame('Cartes — geoloc-map');
        self::assertSelectorExists('link[rel="icon"]');
    }

    public function testPostWithoutSessionTellsNothingWasSavedAndLoginReturnsToTheFormPage(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('POST', '/admin/maps/fleet/edit', server: ['HTTP_REFERER' => 'https://localhost/admin/maps/fleet/edit']);
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', AdministrationLoginEntryPoint::EXPIRED_SESSION_MESSAGE);

        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
        self::assertResponseRedirects('https://localhost/admin/maps/fleet/edit');
    }

    public function testPostOnlyRouteWithoutSessionReturnsToThePageItWasSentFrom(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('POST', '/admin/backups/create', server: ['HTTP_REFERER' => 'https://localhost/admin/backups']);
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
        self::assertResponseRedirects('https://localhost/admin/backups');
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refererWithoutPageOfOriginProvider(): iterable
    {
        yield 'no Referer' => [[]];
        yield 'another host' => [['HTTP_REFERER' => 'https://evil.example/admin/maps/fleet/edit']];
        yield 'login page' => [['HTTP_REFERER' => 'https://localhost/admin/login']];
    }

    /**
     * @param array<string, string> $serverParameters
     */
    #[DataProvider('refererWithoutPageOfOriginProvider')]
    public function testPostWithoutSessionAndWithoutUsableRefererReturnsToTheHomePage(array $serverParameters): void
    {
        $client = $this->createAdministrationClient();

        $client->request('POST', '/admin/maps/fleet/edit', server: $serverParameters);
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', AdministrationLoginEntryPoint::EXPIRED_SESSION_MESSAGE);

        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
        self::assertResponseRedirects('/admin');
    }

    public function testAnonymousGetShowsNoSessionMessageAndStillReturnsToTheRequestedPage(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('GET', '/admin/backups');
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorNotExists('[role="alert"]');

        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
        self::assertResponseRedirects('https://localhost/admin/backups');
    }

    public function testTwoPostsInARowWithoutSessionShowTheExpiredSessionMessageOnce(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('POST', '/admin/maps/fleet/edit', server: ['HTTP_REFERER' => 'https://localhost/admin/maps/fleet/edit']);
        self::assertResponseRedirects('/admin/login');
        $client->request('POST', '/admin/maps/fleet/edit', server: ['HTTP_REFERER' => 'https://localhost/admin/maps/fleet/edit']);
        self::assertResponseRedirects('/admin/login');

        $loginPage = $client->followRedirect();
        $this->assertSame([AdministrationLoginEntryPoint::EXPIRED_SESSION_MESSAGE], $loginPage->filter('[role="alert"]')->each(static fn (Crawler $alert): string => $alert->text()));
    }

    public function testBackgroundRequestWithoutSessionShowsNoMessageAndKeepsNoPageToReturnTo(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('POST', '/admin/maps/fleet/objects/1/source-test', server: self::BACKGROUND_REQUEST_SERVER_PARAMETERS);
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorNotExists('[role="alert"]');

        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
        self::assertResponseRedirects('/admin');
    }

    public function testFormSavedAfterABackgroundRequestWithoutSessionShowsTheExpiredSessionMessageOnce(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('POST', '/admin/maps/fleet/objects/1/source-test', server: self::BACKGROUND_REQUEST_SERVER_PARAMETERS);
        self::assertResponseRedirects('/admin/login');
        $client->request('POST', '/admin/maps/fleet/objects/1/edit', server: ['HTTP_REFERER' => 'https://localhost/admin/maps/fleet/objects/1/edit']);
        self::assertResponseRedirects('/admin/login');

        $loginPage = $client->followRedirect();
        $this->assertSame([AdministrationLoginEntryPoint::EXPIRED_SESSION_MESSAGE], $loginPage->filter('[role="alert"]')->each(static fn (Crawler $alert): string => $alert->text()));

        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
        self::assertResponseRedirects('https://localhost/admin/maps/fleet/objects/1/edit');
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
        $this->assertCount(0, $crawler->filter('link[rel="modulepreload"][href*="_controller"]'));
        $importmap = json_decode($crawler->filter('script[type="importmap"]')->text(null, false), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($importmap);
        $this->assertIsArray($importmap['imports']);
        $this->assertArrayHasKey('@hotwired/stimulus', $importmap['imports']);
        $this->assertArrayHasKey('@hotwired/turbo', $importmap['imports']);
        $this->assertSame('reload', $crawler->filter('script[type="importmap"]')->attr('data-turbo-track'));
        $this->assertNotEmpty(array_filter(array_keys($importmap['imports']), static fn (string $name): bool => str_ends_with($name, 'admin/form_error_summary_controller.js')));
    }

    public function testLoginPageTellsWhoCanResetALostPassword(): void
    {
        $client = $this->createAdministrationClient();
        $crawler = $client->request('GET', '/admin/login');

        self::assertResponseIsSuccessful();
        $this->assertSame('password-help', $crawler->filter('input#password')->attr('aria-describedby'));
        $this->assertSame(
            "Mot de passe perdu ? La personne qui a installé l'application peut le redéfinir.",
            $crawler->filter('#password-help')->text(),
        );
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

    public function testSessionCookieIsHttpOnlyAndLaxAndSecure(): void
    {
        $client = $this->createAdministrationClient();

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $sessionCookie = $this->getSingleResponseCookie($client);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_LAX, $sessionCookie->getSameSite());
        $this->assertTrue($sessionCookie->isSecure());
    }

    /**
     * The worker serves its first request with a Secure cookie as well: the setting must not depend on the request.
     */
    public function testSessionCookieIsSecureOnTheFirstRequestOfAFreshKernel(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('GET', '/admin/login');

        $this->assertTrue($this->getSingleResponseCookie($client)->isSecure());
    }

    public function testLoginPageOverHttpIsRefusedWithoutSession(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('GET', 'http://localhost/admin/login');

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('h1', 'Connexion sécurisée requise');
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertResponseHasAdministrationSecurityHeaders($client);
    }

    /**
     * A browser can still hold a session cookie without the Secure flag, set before HTTPS was mandatory.
     */
    public function testLoginPageOverHttpWithASessionCookieNeverTouchesTheSession(): void
    {
        $client = $this->createAdministrationClient();
        $client->request('GET', '/admin/login');
        $sessionCookieName = $this->getSingleResponseCookie($client)->getName();
        $client->getCookieJar()->clear();
        $client->getCookieJar()->set(new BrowserKitCookie($sessionCookieName, 'clientchosensessionid0001'));

        $client->request('GET', 'http://localhost/admin/login');

        self::assertResponseStatusCodeSame(403);
        self::assertResponseNotHasHeader('Set-Cookie');
        $refusedRequestSession = $client->getRequest()->getSession();
        $this->assertInstanceOf(Session::class, $refusedRequestSession);
        $this->assertSame(0, $refusedRequestSession->getUsageIndex());
    }

    public function testLoginFormPostedOverHttpCostsNoAttemptAndOpensNothing(): void
    {
        $client = $this->createAdministrationClient();

        for ($requestNumber = 1; $requestNumber <= 6; ++$requestNumber) {
            $client->request('POST', 'http://localhost/admin/login', [
                '_username' => 'admin',
                '_password' => self::ADMIN_PASSWORD,
            ]);

            self::assertResponseStatusCodeSame(403);
            self::assertResponseNotHasHeader('Set-Cookie');
        }

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        self::assertResponseRedirects('/admin');
        $this->assertAdministrationIsOpen($client);
    }

    public function testHttpRequestOnDisabledAdministrationStillAnswersNotFound(): void
    {
        $this->useTemporarySqliteDatabase('json');
        $client = static::createClient();

        $client->request('GET', 'http://localhost/admin/login');

        self::assertResponseStatusCodeSame(404);
    }

    public function testLoginWorksBehindATrustedProxyForwardingHttps(): void
    {
        $client = $this->createAdministrationClient(self::PROXY_ADDRESS);

        $client->request('GET', 'http://localhost/admin/login', server: self::FORWARDED_HTTPS_SERVER_PARAMETERS);
        self::assertResponseIsSuccessful();
        $this->assertTrue($this->getSingleResponseCookie($client)->isSecure());

        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD], serverParameters: self::FORWARDED_HTTPS_SERVER_PARAMETERS);
        self::assertResponseRedirects('/admin');

        $client->request('GET', 'http://localhost/admin', server: self::FORWARDED_HTTPS_SERVER_PARAMETERS);
        self::assertResponseIsSuccessful();
    }

    public function testForwardedHttpsFromAnUntrustedProxyIsRefused(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('GET', 'http://localhost/admin/login', server: self::FORWARDED_HTTPS_SERVER_PARAMETERS);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseNotHasHeader('Set-Cookie');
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
        self::assertSelectorTextContains('[role="alert"]', ExpiredFormMessage::TEXT);
        $this->assertAdministrationIsClosed($client);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function refusedLogoutRequestProvider(): iterable
    {
        yield 'POST with a forged token' => ['POST', ['_csrf_token' => 'invalid']];
        yield 'GET' => ['GET', []];
    }

    /**
     * @param array<string, string> $requestParameters
     */
    #[DataProvider('refusedLogoutRequestProvider')]
    public function testRefusedLogoutKeepsTheSessionAndShowsTheExpiredFormMessage(string $httpMethod, array $requestParameters): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request($httpMethod, '/admin/logout', $requestParameters);

        $this->assertRefusedLogoutLeadsToTheMapsWithTheExpiredFormMessage($client);
    }

    /**
     * The logout token is a secret of the session. A token checked against the origin of the request instead has a public value,
     * and any link of the same site could log the administrator out, for example as the page to return to after the login.
     */
    public function testLogoutLinkOfTheSameSiteWithAPublicTokenValueKeepsTheSession(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request('GET', '/admin/logout?_csrf_token=csrf-token', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertRefusedLogoutLeadsToTheMapsWithTheExpiredFormMessage($client);
    }

    public function testTwoRefusedLogoutsInARowShowTheExpiredFormMessageOnce(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->request('POST', '/admin/logout', ['_csrf_token' => 'invalid']);
        self::assertResponseRedirects('/admin', 303);
        $client->request('POST', '/admin/logout', ['_csrf_token' => 'invalid']);
        self::assertResponseRedirects('/admin', 303);

        $mapsPage = $client->followRedirect();
        $this->assertSame([ExpiredFormMessage::TEXT], $mapsPage->filter('[role="alert"][data-flash-type="error"]')->each(static fn (Crawler $alert): string => $alert->text()));
    }

    /**
     * Logging out then in again from a second tab invalidates the token of the logout form of a tab opened before.
     */
    public function testLogoutFormOfATabOpenedBeforeTheLastLoginKeepsTheSessionAndShowsTheExpiredFormMessage(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $olderTabLogoutForm = $this->openLogoutFormThenLogOutFromAnotherTab($client);
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        $client->submit($olderTabLogoutForm);

        $this->assertRefusedLogoutLeadsToTheMapsWithTheExpiredFormMessage($client);
        $client->submitForm('Déconnexion');
        self::assertResponseRedirects('/admin/login');
        $this->assertAdministrationIsClosed($client);
    }

    /**
     * Once the session is closed, the access control refuses the logout before its token is checked.
     */
    public function testLogoutFormOfATabOpenedBeforeALogoutFromAnotherTabLeadsToTheLoginPage(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $olderTabLogoutForm = $this->openLogoutFormThenLogOutFromAnotherTab($client);

        $client->submit($olderTabLogoutForm);

        self::assertResponseRedirects('/admin/login');
        $client->followRedirect();
        self::assertSelectorTextSame('h1', 'Connexion à l\'administration');
        self::assertSelectorNotExists('[role="alert"]');
        $this->assertAdministrationIsClosed($client);
    }

    /**
     * Clearing the cookies of the site, or recreating the container, loses the session of a page still open.
     * Logging out sends nothing to save, so neither the message about unsaved changes nor the page to return to applies.
     */
    public function testLogoutAfterTheSessionWasLostLeadsToTheLoginPageWithoutMessage(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $client->request('GET', '/admin/backups');
        $client->getCookieJar()->clear();

        $client->submitForm('Déconnexion');
        $this->assertLoginPageWithoutMessageLeadsToTheMapsAfterTheLogin($client);
    }

    public function testLogoutAddressOpenedWithoutSessionIsNoPageToReturnToAfterTheLogin(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('GET', '/admin/logout');
        $this->assertLoginPageWithoutMessageLeadsToTheMapsAfterTheLogin($client);
    }

    public function testLogoutFormSentAfterTheLogoutAddressWasOpenedWithoutSessionLeadsToTheMapsAfterTheLogin(): void
    {
        $client = $this->createAdministrationClient();
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $openPageLogoutForm = $client->request('GET', '/admin/backups')->selectButton('Déconnexion')->form();
        $client->getCookieJar()->clear();
        $client->request('GET', '/admin/logout');

        $client->submit($openPageLogoutForm);
        $this->assertLoginPageWithoutMessageLeadsToTheMapsAfterTheLogin($client);
    }

    /**
     * Another site can make the browser send this request without the session cookie: a new cookie in the answer would replace
     * the one of the administrator and log them out. The session storage of the tests sends no cookie for a session started
     * and left empty, the one of production can: the session must not even be started. A session gets its identifier
     * when it starts.
     */
    public function testLogoutSentWithoutSessionCookieStartsNoSessionAndAnswersWithoutCookie(): void
    {
        $client = $this->createAdministrationClient();

        $client->request('POST', '/admin/logout', ['_csrf_token' => 'invalid'], server: ['HTTP_REFERER' => 'https://localhost/admin/backups']);

        self::assertResponseRedirects('/admin/login');
        $this->assertSame([], $client->getResponse()->headers->getCookies());
        $this->assertSame('', $client->getRequest()->getSession()->getId());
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

    /**
     * @return iterable<string, array{bool}>
     */
    public static function wrongPasswordAttemptsProvider(): iterable
    {
        yield 'same username' => [false];
        yield 'distinct usernames' => [true];
    }

    #[DataProvider('wrongPasswordAttemptsProvider')]
    public function testLoginIsBlockedAfterFiveWrongPasswords(bool $changeUsernameAtEachAttempt): void
    {
        $client = $this->createAdministrationClient();
        for ($attemptNumber = 1; $attemptNumber <= 5; ++$attemptNumber) {
            if ($changeUsernameAtEachAttempt) {
                $client->request('GET', '/admin/login');
                $client->submitForm('Se connecter', ['_username' => 'username ' . $attemptNumber, '_password' => 'wrong password']);

                continue;
            }

            $this->submitLoginForm($client, 'wrong password ' . $attemptNumber);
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

    private function createAdministrationClient(?string $trustedProxies = null): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        if (null !== $trustedProxies) {
            $this->replaceTrustedProxiesEnvironmentValue($trustedProxies);
        }
        $this->createDatabaseSchema(self::bootKernel());
        self::ensureKernelShutdown();

        return static::createClient(server: ['HTTP_ACCEPT' => self::TURBO_FORM_ACCEPT_HEADER]);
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

    private function openLogoutFormThenLogOutFromAnotherTab(KernelBrowser $client): Form
    {
        $olderTabLogoutForm = $client->request('GET', '/admin/backups')->selectButton('Déconnexion')->form();
        $client->submitForm('Déconnexion');
        self::assertResponseRedirects('/admin/login');

        return $olderTabLogoutForm;
    }

    private function assertRefusedLogoutLeadsToTheMapsWithTheExpiredFormMessage(KernelBrowser $client): void
    {
        self::assertResponseRedirects('/admin', 303);

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[role="alert"][data-flash-type="error"]', ExpiredFormMessage::TEXT);
    }

    private function assertLoginPageWithoutMessageLeadsToTheMapsAfterTheLogin(KernelBrowser $client): void
    {
        self::assertResponseRedirects('/admin/login');

        $client->followRedirect();
        self::assertSelectorNotExists('[role="alert"]');

        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
        self::assertResponseRedirects('/admin');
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
