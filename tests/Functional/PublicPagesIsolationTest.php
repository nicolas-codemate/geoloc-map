<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class PublicPagesIsolationTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMapPageSendsNoCookieAndStaysFrameable(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertResponseNotHasHeader('X-Frame-Options');
        self::assertResponseNotHasHeader('Content-Security-Policy');
        $this->assertSame([], $client->getCookieJar()->all());
    }

    public function testMapPageLoadsNoAdministrationAsset(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('link[rel="stylesheet"][href^="/assets/styles/admin-"]'));
        $this->assertCount(0, $crawler->filter('link[rel="modulepreload"][href^="/assets/admin-"]'));
        $this->assertStringNotContainsString("import 'admin';", $crawler->filter('script[type="module"]')->text());
    }

    public function testMapPageImportmapNamesNoAdministrationAsset(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $importmap = json_decode($crawler->filter('script[type="importmap"]')->text(null, false), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($importmap);
        $this->assertIsArray($importmap['imports']);
        $this->assertArrayHasKey('app', $importmap['imports']);

        $administrationImports = array_filter(
            $importmap['imports'],
            static fn (string $assetUrl, string $importName): bool => str_contains($importName, 'admin') || str_contains($assetUrl, 'admin'),
            ARRAY_FILTER_USE_BOTH,
        );
        $this->assertSame([], $administrationImports);
    }

    public function testLiveComponentRefreshSendsNoCookie(): void
    {
        $client = static::createClient();

        $refreshResponse = $this->createLiveComponent('MapLive', ['mapName' => 'test_map_always_open'], $client)
            ->call('refreshMap')
            ->response();

        $this->assertSame(200, $refreshResponse->getStatusCode());
        $this->assertSame([], $refreshResponse->headers->getCookies());
        $this->assertFalse($refreshResponse->headers->has('Set-Cookie'));
        $this->assertSame([], $client->getCookieJar()->all());
    }

    public function testMapPageSendsNoCookieToALoggedInAdministrator(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $adminPasswordHash = password_hash('administrator password', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->replaceAdminPasswordHashEnvironmentValue($adminPasswordHash);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([
            ['mapName' => 'fleet', 'objects' => [['name' => 'Sandbox car', 'enable_sandbox' => true]]],
        ]);
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser(new InMemoryUser('admin', $adminPasswordHash, ['ROLE_ADMIN']), 'admin');
        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/fleet');

        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
    }
}
