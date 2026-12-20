<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AdministratorPasswordFromDatabaseLoginTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string VARIABLE_PASSWORD = 'password of the environment variable';

    private const string REPLACEMENT_PASSWORD = 'password that replaces the stored one';

    private const string WRONG_PASSWORD_MESSAGE = 'Mot de passe incorrect.';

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

    public function testStoredHashOpensTheAdministrationWhenTheVariableIsEmpty(): void
    {
        $client = $this->createClientWithStoredHash('', self::hashAdminPassword());

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        self::assertResponseRedirects('/admin');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testWrongPasswordIsRefusedWithTheStoredHash(): void
    {
        $client = $this->createClientWithStoredHash('', self::hashAdminPassword());

        $this->submitLoginForm($client, 'wrong password');

        $this->assertLoginIsRefused($client);
    }

    public function testNonEmptyVariableWinsOverTheStoredHash(): void
    {
        $variableHash = password_hash(self::VARIABLE_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        $client = $this->createClientWithStoredHash($variableHash, self::hashAdminPassword());

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $this->assertLoginIsRefused($client);

        $this->submitLoginForm($client, self::VARIABLE_PASSWORD);
        self::assertResponseRedirects('/admin');
    }

    public function testHashStoredWhileTheKernelRunsIsUsedWithoutRestart(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue('');
        $this->createDatabaseSchema(self::bootKernel());
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->disableReboot();

        $client->request('GET', '/admin/login');
        self::assertResponseStatusCodeSame(404);

        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        self::assertResponseRedirects('/admin');
    }

    public function testSessionIsLoggedOutAtTheNextRequestOnceTheStoredHashIsReplaced(): void
    {
        $client = $this->createClientWithStoredHash('', self::hashAdminPassword());
        $this->submitLoginForm($client, self::ADMIN_PASSWORD);
        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $this->storeAdministratorPasswordHash(password_hash(self::REPLACEMENT_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));

        $client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/login');
    }

    public function testUserNameOtherThanAdminIsRefusedWithTheRightPassword(): void
    {
        $client = $this->createClientWithStoredHash('', self::hashAdminPassword());

        $client->request('GET', '/admin/login');
        $client->submitForm('Se connecter', ['_username' => 'root', '_password' => self::ADMIN_PASSWORD]);

        $this->assertLoginIsRefused($client);
    }

    public function testStoredHashAndKeyFileOpenTheAdministrationWithBothVariablesEmpty(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue('');
        $testSuiteEncryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'] ?? null;
        $this->assertIsString($testSuiteEncryptionKey);
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile($testSuiteEncryptionKey . "\n");
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
        self::ensureKernelShutdown();
        $client = static::createClient();

        $this->submitLoginForm($client, self::ADMIN_PASSWORD);

        self::assertResponseRedirects('/admin');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function createClientWithStoredHash(string $variableHash, string $storedHash): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue($variableHash);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeAdministratorPasswordHash($storedHash);
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function submitLoginForm(KernelBrowser $client, string $password): void
    {
        $client->request('GET', '/admin/login');
        $client->submitForm('Se connecter', ['_password' => $password]);
    }

    private function assertLoginIsRefused(KernelBrowser $client): void
    {
        self::assertResponseRedirects('/admin/login');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', self::WRONG_PASSWORD_MESSAGE);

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
