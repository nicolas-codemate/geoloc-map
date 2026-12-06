<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\User\InMemoryUser;

class AdministrationConfigurationExportTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use ClockSensitiveTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-7d1e5a';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testPageShowsTheExportFormAndThePlaintextWarning(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/configuration');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Export et import');
        self::assertSelectorTextSame('h2', 'Exporter la configuration');
        self::assertSelectorTextSame(
            'p[role="note"]',
            "Le fichier exporté contient les secrets en clair (clés d'API, jetons) : conservez-le en lieu sûr et supprimez-le après usage.",
        );
        $exportForm = $crawler->selectButton('Exporter')->form();
        $this->assertSame('POST', $exportForm->getMethod());
        $this->assertStringEndsWith('/admin/configuration/export', $exportForm->getUri());
        $this->assertSame('false', $crawler->filter('form[action="/admin/configuration/export"]')->attr('data-turbo'));
        self::assertResponseHasAdministrationSecurityHeaders($client);
    }

    public function testNavigationLinksToThePageAndMarksItAsTheCurrentPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin');
        $this->assertSame('/admin/configuration', $crawler->filter('nav[aria-label="Administration"]')->selectLink('Export et import')->attr('href'));

        $client->request('GET', '/admin/configuration');
        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Export et import');
        self::assertSelectorTextContains('nav[aria-label="Administration"]', 'Sauvegardes');
    }

    public function testExportDownloadsTheStoredConfigurationAsAJsonFile(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-06 10:00:00'));
        $fixtureMapConfigurations = $this->readFixtureMapConfigurations();
        $client = $this->createLoggedInAdministrationClientWithMaps($fixtureMapConfigurations);

        $crawler = $client->request('GET', '/admin/configuration');
        $client->submit($crawler->selectButton('Exporter')->form());

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename=geoloc-map-configuration-20261206-100000.json');
        self::assertResponseHasAdministrationSecurityHeaders($client);
        $downloadedJson = (string) $client->getResponse()->getContent();
        $this->assertSame($fixtureMapConfigurations, json_decode($downloadedJson, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testExportHoldsTheQueryParametersInClear(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);

        $crawler = $client->request('GET', '/admin/configuration');
        $client->submit($crawler->selectButton('Exporter')->form());

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('"api_key": "' . self::SECRET_API_KEY . '"', (string) $client->getResponse()->getContent());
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
    public function testExportWithoutAValidTokenIsRefused(array $postedParameters): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);

        $client->request('POST', '/admin/configuration/export', $postedParameters);

        $this->assertExportWasRefusedBecauseTheFormExpired($client);
    }

    public function testTokenOfAnotherFormDoesNotExport(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $mapId = (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', ['delivery_van']);
        $deleteMapCrawler = $client->request('GET', '/admin/maps/' . $mapId . '/delete');
        $deleteMapToken = $deleteMapCrawler->filter('input[name="_token"]')->attr('value');

        $client->request('POST', '/admin/configuration/export', ['_token' => $deleteMapToken]);

        $this->assertExportWasRefusedBecauseTheFormExpired($client);
    }

    public function testObjectsThatCannotBeDecryptedRefuseTheExportAndAreNamed(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildDeliveryVanMap()]);
        $this->alterStoredQueryParameters('Van');

        $crawler = $client->request('GET', '/admin/configuration');
        $client->submit($crawler->selectButton('Exporter')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/configuration');
        $client->followRedirect();
        self::assertSelectorTextSame(
            'p[role="alert"]',
            "L'export est impossible : 1 objet(s) ne peuvent pas être déchiffrés. Vérifiez GEOLOC_ENCRYPTION_KEY. Objets concernés : carte « delivery_van », objet « Van ».",
        );
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function protectedRequestProvider(): iterable
    {
        yield 'GET page' => ['GET', '/admin/configuration'];
        yield 'POST export' => ['POST', '/admin/configuration/export'];
        yield 'GET export' => ['GET', '/admin/configuration/export'];
    }

    #[DataProvider('protectedRequestProvider')]
    public function testAnonymousVisitorIsSentToTheLoginPage(string $httpMethod, string $path): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request($httpMethod, $path);

        self::assertResponseRedirects('/admin/login');
    }

    #[DataProvider('protectedRequestProvider')]
    public function testJsonModeAnswersNotFound(string $httpMethod, string $path): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request($httpMethod, $path);

        self::assertResponseStatusCodeSame(404);
    }

    private function assertExportWasRefusedBecauseTheFormExpired(KernelBrowser $client): void
    {
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/configuration');
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) $client->getResponse()->getContent());

        $client->followRedirect();
        self::assertSelectorTextSame('p[role="alert"]', "L'export a été refusé : le formulaire a expiré. Recommencez.");
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDeliveryVanMap(): array
    {
        return [
            'mapName' => 'delivery_van',
            'objects' => [
                ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_API_KEY], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readFixtureMapConfigurations(): array
    {
        $fixtureMapConfigurations = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/geoloc_test.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertIsList($fixtureMapConfigurations);

        return $fixtureMapConfigurations;
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function createLoggedInAdministrationClientWithMaps(array $pivotMapConfigurations): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $adminPasswordHash = self::hashAdminPassword();
        $this->replaceAdminPasswordHashEnvironmentValue($adminPasswordHash);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations($pivotMapConfigurations);
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser(new InMemoryUser('admin', $adminPasswordHash, ['ROLE_ADMIN']), 'admin');

        return $client;
    }
}
