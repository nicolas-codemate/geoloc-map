<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class NotConfiguredDatabaseModeTest extends WebTestCase
{
    use DeliveryVanMapTrait;
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'delivery_van';

    private const array ADMINISTRATION_PATHS = ['/admin', '/admin/', '/admin/login', '/admin/unknown'];

    private string $testSuiteEncryptionKey;

    protected function setUp(): void
    {
        $testSuiteEncryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'] ?? null;
        $this->assertIsString($testSuiteEncryptionKey);
        $this->testSuiteEncryptionKey = $testSuiteEncryptionKey;

        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue('');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeDeliveryVanMap('secret-api-key-not-configured-2b7d');
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testWithoutKeyNorHashNoMapIsServedAndTheAdministrationAnswersNotFoundWithoutSession(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        $client = static::createClient();

        $client->request('GET', '/' . self::MAP_NAME);
        self::assertResponseStatusCodeSame(404);

        $this->assertEveryAdministrationPathAnswersNotFoundWithoutSession($client);
    }

    public function testWithAKeyButNoHashTheMapsAreServedAndTheAdministrationAnswersNotFound(): void
    {
        $client = static::createClient();

        $client->request('GET', '/' . self::MAP_NAME);
        self::assertResponseIsSuccessful();

        $this->assertEveryAdministrationPathAnswersNotFoundWithoutSession($client);
    }

    public function testWithAHashButNoKeyTheAdministrationAnswersNotFound(): void
    {
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->removeEncryptionKeyEnvironmentValue();
        $client = static::createClient();

        $this->assertEveryAdministrationPathAnswersNotFoundWithoutSession($client);
    }

    public function testKeyFileWrittenWhileTheKernelRunsServesTheMapsAtTheNextRequest(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        $client = static::createClient();
        $client->disableReboot();

        $client->request('GET', '/' . self::MAP_NAME);
        self::assertResponseStatusCodeSame(404);

        $this->writeEncryptionKeyFile($this->testSuiteEncryptionKey . "\n");
        $client->request('GET', '/' . self::MAP_NAME);
        self::assertResponseIsSuccessful();
    }

    public function testMalformedKeyFileWrittenWhileTheKernelRunsHidesTheMapsWithoutAServerError(): void
    {
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile($this->testSuiteEncryptionKey . "\n");
        $client = static::createClient();
        $client->disableReboot();

        $client->request('GET', '/' . self::MAP_NAME);
        self::assertResponseIsSuccessful();

        $this->writeEncryptionKeyFile('not a key');
        $client->request('GET', '/' . self::MAP_NAME);
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/admin/login');
        self::assertResponseStatusCodeSame(404);
    }

    private function assertEveryAdministrationPathAnswersNotFoundWithoutSession(KernelBrowser $client): void
    {
        foreach (self::ADMINISTRATION_PATHS as $administrationPath) {
            $client->request('GET', $administrationPath);

            self::assertResponseStatusCodeSame(404, $administrationPath);
            $this->assertSame([], $client->getResponse()->headers->getCookies(), $administrationPath);
        }
    }
}
