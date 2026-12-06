<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;

class AdministrationActivationTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const array ADMINISTRATION_PATHS = ['/admin', '/admin/', '/admin/login', '/%61dmin/login', '/admin/unknown'];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function disabledAdministrationPathProvider(): iterable
    {
        $recognizedHash = password_hash('administrator password', PASSWORD_BCRYPT, ['cost' => 4]);
        $disabledAdministrationSettings = [
            'json mode with a recognized hash' => ['json', $recognizedHash],
            'database mode without hash' => ['database', ''],
            'database mode with a malformed hash' => ['database', '$2y$13'],
        ];

        foreach ($disabledAdministrationSettings as $settingsLabel => [$configurationSource, $adminPasswordHash]) {
            foreach (self::ADMINISTRATION_PATHS as $administrationPath) {
                yield $settingsLabel . ', ' . $administrationPath => [$configurationSource, $adminPasswordHash, $administrationPath];
            }
        }
    }

    #[DataProvider('disabledAdministrationPathProvider')]
    public function testDisabledAdministrationAnswersNotFound(string $configurationSource, string $adminPasswordHash, string $administrationPath): void
    {
        $this->useTemporarySqliteDatabase($configurationSource);
        $this->replaceAdminPasswordHashEnvironmentValue($adminPasswordHash);
        $client = static::createClient();

        foreach (['GET', 'POST'] as $httpMethod) {
            $client->request($httpMethod, $administrationPath);

            self::assertResponseStatusCodeSame(404, $httpMethod . ' ' . $administrationPath);
        }
    }

    public function testJsonModeAnswersNotFoundWithoutCreatingTheDataDirectory(): void
    {
        $temporarySqliteDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($temporarySqliteDirectory);
        $client = static::createClient();

        $client->request('GET', '/admin');

        self::assertResponseStatusCodeSame(404);
        $this->assertDirectoryDoesNotExist($temporarySqliteDirectory);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function encodedAndPlainAdministrationPathProvider(): iterable
    {
        yield 'plain path' => ['/admin'];
        yield 'percent-encoded path' => ['/%61dmin/login'];
    }

    #[DataProvider('encodedAndPlainAdministrationPathProvider')]
    public function testNotFoundUnderTheAdministrationCarriesTheSecurityHeaders(string $administrationPath): void
    {
        $this->useTemporarySqliteDatabase('json');
        $client = static::createClient();

        $client->request('GET', $administrationPath);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('Content-Security-Policy', "frame-ancestors 'none'");
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        $this->assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reservedMapPathProvider(): iterable
    {
        foreach (['GET', 'POST'] as $httpMethod) {
            yield $httpMethod . ' /admin' => [$httpMethod, '/admin'];
            yield $httpMethod . ' /admin/' => [$httpMethod, '/admin/'];
        }
    }

    #[DataProvider('reservedMapPathProvider')]
    public function testAdminIsNeverRoutedAsAMapName(string $httpMethod, string $reservedPath): void
    {
        self::bootKernel();
        $router = static::getContainer()->get('router');
        $this->assertInstanceOf(RequestMatcherInterface::class, $router);

        try {
            $matchedRouteName = $router->matchRequest(Request::create($reservedPath, $httpMethod))['_route'] ?? null;
        } catch (ResourceNotFoundException) {
            $matchedRouteName = null;
        }

        $this->assertNotSame('map', $matchedRouteName);
        $this->assertSame('map', $router->matchRequest(Request::create('/administrator', $httpMethod))['_route']);
    }

    public function testMapNamedAdminIsNotServedWhileOtherMapsAre(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $sandboxObject = ['name' => 'Sandbox car', 'enable_sandbox' => true];
        $this->storeMapConfigurations([
            ['mapName' => 'admin', 'objects' => [$sandboxObject]],
            ['mapName' => 'fleet', 'objects' => [$sandboxObject]],
        ]);
        self::ensureKernelShutdown();
        $client = static::createClient();

        $client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/fleet');
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('X-Frame-Options');
    }
}
