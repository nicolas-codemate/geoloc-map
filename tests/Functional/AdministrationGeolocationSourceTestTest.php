<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Form\ExpiredFormMessage;
use App\Tests\Support\HttpsByDefaultKernelBrowser;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\ProgrammableHttpClient;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;

class AdministrationGeolocationSourceTestTest extends WebTestCase
{
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string CREATE_BUTTON_LABEL = "Créer l'objet";

    private const string SAVE_BUTTON_LABEL = "Enregistrer l'objet";

    private const string STORED_SECRET = 'STORED-SECRET-4f9a';

    private const string SOURCE_URL = 'https://api.example.com/truck';

    private const string URL_PASSWORD = 'S3cretPass';

    private const array MAP_WITHOUT_OBJECT = ['mapName' => 'fleet'];

    private const array MAP_WITH_A_SECRET_OBJECT = [
        'mapName' => 'fleet',
        'objects' => [
            [
                'name' => 'Truck',
                'url' => self::SOURCE_URL,
                'query_params' => ['device_id' => 'truck-42', 'apikey' => self::STORED_SECRET],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ],
        ],
    ];

    /** @var list<string> */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        $this->requestedUrls = [];
    }

    protected function tearDown(): void
    {
        $this->clearCachePool('cache.rate_limiter');
        $this->clearCachePool('geolocated_objects');

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testNewObjectFormShowsTheTestButtonWithItsRoute(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);

        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        self::assertResponseIsSuccessful();
        $testButton = $crawler->filter('button[data-geolocation-source-test-url]');
        $this->assertSame('Tester la source', $testButton->text());
        $this->assertSame('button', $testButton->attr('type'));
        $this->assertSame('/admin/maps/' . $this->fetchMapId('fleet') . '/objects/source-test', $testButton->attr('data-geolocation-source-test-url'));
        $this->assertSame(ExpiredFormMessage::TEXT, $testButton->attr('data-expired-form-message'));
        $this->assertCount(1, $crawler->filter('[data-geolocation-source-test-result][aria-live="polite"]'));
    }

    public function testEditObjectFormShowsTheTestButtonWithItsRoute(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT], keepKernelBetweenRequests: true);

        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        self::assertResponseIsSuccessful();
        $expectedRoute = '/admin/maps/' . $this->fetchMapId('fleet') . '/objects/' . $this->fetchObjectId('Truck') . '/source-test';
        $this->assertSame($expectedRoute, $crawler->filter('button[data-geolocation-source-test-url]')->attr('data-geolocation-source-test-url'));
    }

    public function testValidSourceShowsTheCoordinatesAndAMapLink(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 48.8575, "lng": 2.3514}'));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, $this->validHttpSourceFields());

        self::assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('La source répond.', $fragmentCrawler->filter('[role="status"]')->text());
        $this->assertStringContainsString('Statut HTTP : 200', $fragmentCrawler->text());
        $this->assertStringContainsString('Latitude : 48.8575', $fragmentCrawler->text());
        $this->assertStringContainsString('Longitude : 2.3514', $fragmentCrawler->text());
        $mapLink = $fragmentCrawler->selectLink('Voir ce point sur OpenStreetMap');
        $this->assertStringStartsWith('https://www.openstreetmap.org/', $mapLink->attr('href'));
        $this->assertSame('noopener noreferrer', $mapLink->attr('rel'));
        $this->assertSame('_blank', $mapLink->attr('target'));
        $this->assertSame([self::SOURCE_URL . '?device_id=abc'], $this->requestedUrls);
    }

    public function testQueryParameterValueThatIsNotUtf8StillGivesATestResult(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 48.8575, "lng": 2.3514}'));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $sourceFieldsWithAnInvalidUtf8Value = [
            ...$this->validHttpSourceFields(),
            'queryParameters' => [['key' => 'device_id', 'value' => "ab\xC3\x28c", 'storedKey' => '']],
        ];
        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, $sourceFieldsWithAnInvalidUtf8Value);

        self::assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('La source répond.', $fragmentCrawler->filter('[role="status"]')->text());
        $this->assertCount(1, $this->requestedUrls);
    }

    public function testSourceAnsweringUnauthorizedShowsTheStatusAndTheApiKeyHint(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('', ['http_code' => 401]));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, $this->validHttpSourceFields());

        self::assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('La source a répondu avec le statut HTTP 401. Vérifiez la clé d\'API.', $fragmentCrawler->filter('[role="alert"]')->text());
    }

    public function testSourceAnsweringHtmlShowsTheReceivedContentType(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('<html></html>', ['response_headers' => ['content-type' => 'text/html']]));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, $this->validHttpSourceFields());

        $this->assertStringContainsString('La réponse n\'est pas du JSON (type de contenu reçu : text/html).', $fragmentCrawler->filter('[role="alert"]')->text());
    }

    public function testWrongLatitudePathListsTheKeysFoundAtThatLevel(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"latitude": 48.8575, "longitude": 2.3514}'));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, [...$this->validHttpSourceFields(), 'latitudeJsonPath' => 'data.lat']);

        $this->assertStringContainsString(
            'Le segment « data » du chemin de la latitude « data.lat » est introuvable. Clés présentes à ce niveau : latitude, longitude.',
            $fragmentCrawler->filter('[role="alert"]')->text(),
        );
    }

    public function testStoredSecretLeftEmptyIsSentToTheSourceAndNeverReturned(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 48.8575, "lng": 2.3514}'));
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $this->postSourceTest($client, $crawler, self::SAVE_BUTTON_LABEL, []);

        self::assertResponseStatusCodeSame(200);
        $this->assertCount(1, $this->requestedUrls);
        $this->assertStringContainsString('apikey=' . self::STORED_SECRET, $this->requestedUrls[0]);
        $this->assertStringContainsString('device_id=truck-42', $this->requestedUrls[0]);
        $this->assertStringNotContainsString(self::STORED_SECRET, (string) $client->getResponse()->getContent());
        $this->assertStringContainsString('apikey=[masqué]', (string) $client->getResponse()->getContent());
    }

    public function testTypedSecretIsSentToTheSourceAndNeverReturned(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('', ['http_code' => 403]));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, [
            ...$this->validHttpSourceFields(),
            'queryParameters' => [['key' => 'apikey', 'value' => 'TYPED-SECRET-7c21', 'storedKey' => '']],
        ]);

        $this->assertStringContainsString('apikey=TYPED-SECRET-7c21', $this->requestedUrls[0]);
        $this->assertStringNotContainsString('TYPED-SECRET-7c21', (string) $client->getResponse()->getContent());
    }

    public function testStoredSecretEchoedByTheSourceAsAValueIsMaskedInTheResult(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static function (string $requestedUrl): MockResponse {
            parse_str((string) parse_url($requestedUrl, PHP_URL_QUERY), $receivedQueryParameters);

            return new MockResponse(json_encode(['args' => $receivedQueryParameters, 'lng' => 2.1], JSON_THROW_ON_ERROR));
        });
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::SAVE_BUTTON_LABEL, ['latitudeJsonPath' => 'args.apikey']);

        self::assertResponseStatusCodeSame(200);
        $this->assertCount(1, $this->requestedUrls);
        $this->assertStringContainsString('apikey=' . self::STORED_SECRET, $this->requestedUrls[0]);
        $this->assertStringContainsString('La latitude reçue n\'est pas un nombre : "[masqué]".', $fragmentCrawler->filter('[role="alert"]')->text());
        $this->assertStringNotContainsString(self::STORED_SECRET, (string) $client->getResponse()->getContent());
    }

    public function testCoordinateOutsideItsRangeNamesTheCauseAndTheValue(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 48.8575, "lng": 181}'));
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::SAVE_BUTTON_LABEL, []);

        self::assertResponseStatusCodeSame(200);
        $alertText = $fragmentCrawler->filter('[role="alert"]')->text();
        $this->assertStringContainsString('Coordonnée hors plage', $alertText);
        $this->assertStringContainsString('181', $alertText);
    }

    public function testStoredSecretEchoedByTheSourceAsAKeyIsMaskedInTheResult(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static function (string $requestedUrl): MockResponse {
            parse_str((string) parse_url($requestedUrl, PHP_URL_QUERY), $receivedQueryParameters);

            return new MockResponse(json_encode(
                ['devices' => [(string) $receivedQueryParameters['apikey'] => ['lat' => 48.1, 'lng' => 2.1]]],
                JSON_THROW_ON_ERROR,
            ));
        });
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::SAVE_BUTTON_LABEL, ['latitudeJsonPath' => 'devices.lat', 'longitudeJsonPath' => 'devices.lng']);

        self::assertResponseStatusCodeSame(200);
        $this->assertCount(1, $this->requestedUrls);
        $this->assertStringContainsString('apikey=' . self::STORED_SECRET, $this->requestedUrls[0]);
        $this->assertStringContainsString('Clés présentes à ce niveau : [masqué].', $fragmentCrawler->filter('[role="alert"]')->text());
        $this->assertStringNotContainsString(self::STORED_SECRET, (string) $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function sourceStatusCodeProvider(): iterable
    {
        yield 'source answers 200' => [200];
        yield 'source answers 401' => [401];
    }

    #[DataProvider('sourceStatusCodeProvider')]
    public function testUserNameAndPasswordWrittenInTheUrlNeverReachTheResult(int $sourceStatusCode): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 48.8575, "lng": 2.3514}', ['http_code' => $sourceStatusCode]));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, [
            ...$this->validHttpSourceFields(),
            'url' => 'https://tracker:' . self::URL_PASSWORD . '@api.example.com/truck',
        ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame([self::SOURCE_URL . '?device_id=abc'], $this->requestedUrls);
        $this->assertStringContainsString('URL appelée : https://[redacted]@api.example.com/truck?device_id=abc', $fragmentCrawler->text());
        $this->assertStringNotContainsString(self::URL_PASSWORD, (string) $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{array<string, string>, list<array{string|null, string}>}>
     */
    public static function refusedSourceFieldsProvider(): iterable
    {
        yield 'url with another scheme' => [
            ['url' => 'ftp://files.example.com/position'],
            [['geolocated_object_url', 'URL : Saisissez une adresse absolue commençant par http:// ou https://.']],
        ];
        yield 'empty path' => [
            ['longitudeJsonPath' => ''],
            [['geolocated_object_longitudeJsonPath', 'Chemin de la longitude : Le chemin est obligatoire pour une source HTTP.']],
        ];
        yield 'both paths empty' => [
            ['latitudeJsonPath' => '', 'longitudeJsonPath' => ''],
            [
                ['geolocated_object_latitudeJsonPath', 'Chemin de la latitude : Le chemin est obligatoire pour une source HTTP.'],
                ['geolocated_object_longitudeJsonPath', 'Chemin de la longitude : Le chemin est obligatoire pour une source HTTP.'],
            ],
        ];
        yield 'missing source type' => [
            ['sourceType' => ''],
            [['geolocated_object_sourceType', 'Type de source : Choisissez un type de source.']],
        ];
        yield 'simulation' => [
            ['sourceType' => 'sandbox'],
            [[null, 'La simulation n\'appelle aucune source : il n\'y a rien à tester.']],
        ];
    }

    /**
     * @param array<string, string> $refusedFieldValues
     * @param list<array{string|null, string}> $expectedParagraphs field id (null when no field) and text of each paragraph
     */
    #[DataProvider('refusedSourceFieldsProvider')]
    public function testRefusedSourceFieldsAnswer422AndTheSourceIsNeverCalled(array $refusedFieldValues, array $expectedParagraphs): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 1, "lng": 2}'));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, [...$this->validHttpSourceFields(), ...$refusedFieldValues]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHasHeader('X-Geolocation-Source-Test-Fragment');
        $paragraphs = $fragmentCrawler->filter('[role="alert"] p');
        $this->assertCount(count($expectedParagraphs), $paragraphs);
        foreach ($expectedParagraphs as $paragraphIndex => [$expectedFieldId, $expectedText]) {
            $paragraph = $paragraphs->eq($paragraphIndex);
            $this->assertSame($expectedText, trim($paragraph->text()));
            $this->assertSame($expectedFieldId, $paragraph->attr('data-source-test-field-id'));
        }
        $this->assertSame([], $this->requestedUrls);
    }

    public function testEleventhTestInAMinuteIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 48.8575, "lng": 2.3514}'));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        for ($testNumber = 1; $testNumber <= 10; ++$testNumber) {
            $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, $this->validHttpSourceFields());
            self::assertResponseStatusCodeSame(200);
        }
        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, $this->validHttpSourceFields());

        self::assertResponseStatusCodeSame(429);
        $this->assertStringContainsString('Trop de tests en une minute.', $fragmentCrawler->filter('[role="alert"]')->text());
        $this->assertMatchesRegularExpression('/^\d+$/', (string) $client->getResponse()->headers->get('Retry-After'));
        $this->assertCount(10, $this->requestedUrls);
    }

    /**
     * @return iterable<string, array{bool, array<string, string>}>
     */
    public static function invalidCsrfTokenProvider(): iterable
    {
        yield 'missing token' => [false, []];
        yield 'wrong token' => [true, ['_token' => 'not-the-token']];
    }

    /**
     * @param array<string, string> $tokenFieldValues
     */
    #[DataProvider('invalidCsrfTokenProvider')]
    public function testInvalidCsrfTokenIsRefusedAndTheSourceIsNeverCalled(bool $withCsrfToken, array $tokenFieldValues): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 1, "lng": 2}'));
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $fragmentCrawler = $this->postSourceTest($client, $crawler, self::CREATE_BUTTON_LABEL, [...$this->validHttpSourceFields(), ...$tokenFieldValues], withCsrfToken: $withCsrfToken);

        self::assertResponseStatusCodeSame(403);
        $this->assertStringContainsString(ExpiredFormMessage::TEXT, $fragmentCrawler->filter('[role="alert"]')->text());
        $this->assertSame([], $this->requestedUrls);
    }

    public function testTestingAnObjectOfAnotherMapIsNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT, ['mapName' => 'other']], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 1, "lng": 2}'));
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $formValues = $crawler->selectButton(self::SAVE_BUTTON_LABEL)->form()->getPhpValues();

        $client->request('POST', '/admin/maps/' . $this->fetchMapId('other') . '/objects/' . $this->fetchObjectId('Truck') . '/source-test', $formValues);

        self::assertResponseStatusCodeSame(404);
        $this->assertSame([], $this->requestedUrls);
    }

    public function testVisitorNotLoggedInIsRedirectedToTheLoginPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT], keepKernelBetweenRequests: true);
        $this->programSource($client, static fn (): MockResponse => new MockResponse('{"lat": 1, "lng": 2}'));
        $sourceTestUrl = '/admin/maps/' . $this->fetchMapId('fleet') . '/objects/source-test';

        $anonymousClient = new HttpsByDefaultKernelBrowser($client->getKernel());
        $anonymousClient->disableReboot();
        $anonymousClient->request('POST', $sourceTestUrl, ['geolocated_object' => $this->validHttpSourceFields()]);

        $this->assertTrue($anonymousClient->getResponse()->isRedirect('https://localhost/admin/login'));
        $this->assertSame([], $this->requestedUrls);
    }

    /**
     * @return array<string, mixed>
     */
    private function validHttpSourceFields(): array
    {
        return [
            'sourceType' => 'http',
            'url' => self::SOURCE_URL,
            'queryParameters' => [['key' => 'device_id', 'value' => 'abc', 'storedKey' => '']],
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ];
    }

    /**
     * @param callable(string): MockResponse $buildResponse receives the requested URL
     */
    private function programSource(KernelBrowser $client, callable $buildResponse): void
    {
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);

        $programmableHttpClient->respondWith(function (string $method, string $url) use ($buildResponse): MockResponse {
            $this->requestedUrls[] = $url;

            return $buildResponse($url);
        });
    }

    /**
     * Posts the form of the page, with the given fields replacing the rendered ones, to the route of its test button.
     *
     * @param array<string, mixed> $fieldValues
     */
    private function postSourceTest(KernelBrowser $client, Crawler $formPageCrawler, string $submitButtonLabel, array $fieldValues, bool $withCsrfToken = true): Crawler
    {
        $sourceTestUrl = (string) $formPageCrawler->filter('button[data-geolocation-source-test-url]')->attr('data-geolocation-source-test-url');
        $submittedValues = $formPageCrawler->selectButton($submitButtonLabel)->form()->getPhpValues()['geolocated_object'];
        $submittedValues = [...$submittedValues, ...$fieldValues];
        if (!$withCsrfToken) {
            unset($submittedValues['_token']);
        }

        return $client->request('POST', $sourceTestUrl, ['geolocated_object' => $submittedValues]);
    }

    private function clearCachePool(string $poolServiceId): void
    {
        $cachePool = static::getContainer()->get($poolServiceId);
        $this->assertInstanceOf(CacheItemPoolInterface::class, $cachePool);
        $cachePool->clear();
    }

    private function newObjectUrl(string $mapName): string
    {
        return '/admin/maps/' . $this->fetchMapId($mapName) . '/objects/new';
    }

    private function editObjectUrl(string $mapName, string $objectName): string
    {
        return '/admin/maps/' . $this->fetchMapId($mapName) . '/objects/' . $this->fetchObjectId($objectName) . '/edit';
    }

    private function fetchObjectId(string $objectName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [$objectName]);
    }
}
