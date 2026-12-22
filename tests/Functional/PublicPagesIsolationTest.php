<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class PublicPagesIsolationTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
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

    public function testMapPageOverHttpIsServedWithoutCookie(): void
    {
        $client = static::createClient();
        $client->request('GET', 'http://localhost/test_map_always_open');

        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
    }

    public function testMapPageLoadsNoAdministrationAsset(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('link[rel="stylesheet"][href^="/assets/styles/admin-"]'));
        $this->assertCount(0, $crawler->filter('link[rel="modulepreload"][href^="/assets/admin-"]'));
        $this->assertStringNotContainsString("import 'admin';", $crawler->filter('script[type="module"]')->text());

        $imports = $this->readImportmapImports($crawler);
        $this->assertArrayHasKey('app', $imports);

        $administrationImports = array_filter(
            $imports,
            static fn (string $assetUrl, string $importName): bool => str_contains($importName, 'admin') || str_contains($assetUrl, 'admin'),
            ARRAY_FILTER_USE_BOTH,
        );
        $this->assertSame([], $administrationImports);
    }

    public function testMapPageLoadsNoTurbo(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $imports = $this->readImportmapImports($crawler);
        $preloadedUrls = $crawler->filter('link[rel="modulepreload"]')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
        $loadedNames = [...array_keys($imports), ...array_values($imports), ...$preloadedUrls];
        $this->assertContains('app', $loadedNames);
        $this->assertSame([], array_values(array_filter($loadedNames, static fn (string $name): bool => str_contains(strtolower($name), 'turbo'))));
    }

    public function testLiveComponentRefreshSendsNoCookie(): void
    {
        $client = static::createClient();

        $refreshResponse = $this->createLiveComponent('MapLive', ['mapName' => 'test_map_always_open'], $client)
            ->call('refreshMap')
            ->response();

        $this->assertSame(200, $refreshResponse->getStatusCode());
        $this->assertFalse($refreshResponse->headers->has('Set-Cookie'));
        $this->assertSame([], $client->getCookieJar()->all());
    }

    public function testMapPageSendsNoCookieToALoggedInAdministrator(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => 'Sandbox car', 'enable_sandbox' => true]]],
        ]);
        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/fleet');

        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
    }

    /**
     * @return array<string, string>
     */
    private function readImportmapImports(Crawler $crawler): array
    {
        $importmap = json_decode($crawler->filter('script[type="importmap"]')->text(null, false), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($importmap);
        $this->assertIsArray($importmap['imports']);

        return $importmap['imports'];
    }
}
