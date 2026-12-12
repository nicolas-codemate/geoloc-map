<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\GeolocationSourceFailure;
use App\Model\GeolocationSourceStatus;
use App\Model\SourceStateTextSegment;
use App\Service\GeolocationSourceStatusDescriber;
use App\Service\GeolocationSourceStatusStore;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Tests\Support\ProgrammableHttpClient;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Twig\Components\MapLive;
use DateTimeImmutable;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A public refresh sends its request to the source of an object, then the administrator saves the object with another source
 * before the answer comes back: that answer must not be recorded as the state of the saved object.
 */
class GeolocatedObjectSavedDuringAPublicRefreshSourceStatusTest extends WebTestCase
{
    use LoggedInAdministrationClientTrait;
    use MapLiveBuildingTrait;
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'Delivery fleet';
    private const string OBJECT_NAME = 'Delivery truck';
    private const string PREVIOUS_SOURCE_URL = 'https://api.example.com/previous-source';
    private const string NEW_SOURCE_URL = 'https://api.example.com/new-source';
    private const string NO_STATUS = 'no status';
    private const string NOT_READ = 'not read';

    private const array MAP = [
        'mapName' => self::MAP_NAME,
        'default_latitude' => 48.8575,
        'default_longitude' => 2.3514,
        'default_zoom_level' => 12,
        'refresh_interval' => 5000,
        'time_ranges' => [],
        'objects' => [
            [
                'name' => self::OBJECT_NAME,
                'url' => self::PREVIOUS_SOURCE_URL,
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ],
        ],
    ];

    private const array STATE_OF_AN_OBJECT_SAVED_WITH_A_NEW_SOURCE = [
        'answer of the save' => 303,
        'URL stored after the save' => self::NEW_SOURCE_URL,
        'state right after the forget of the save' => self::NO_STATUS,
        'calls to the previous source' => 1,
        'calls to the new source before the list is read' => 0,
        'flash message' => "L'objet « Delivery truck » a été modifié.",
        'state of the object in the list' => 'Aucune position reçue',
        'class of the state of the object' => 'source-state source-state-waiting',
        'sources of the map in /admin' => 'Aucune position reçue',
        'state of the object after the next public refresh' => "Position reçue il y a moins d'une minute",
    ];

    private bool $usesThePoolOfTheContainer = false;
    private int $previousSourceCallsCount = 0;
    private int $newSourceCallsCount = 0;
    private ?int $saveResponseStatusCode = null;
    private string $statusRightAfterTheSave = self::NOT_READ;

    protected function setUp(): void
    {
        $this->usesThePoolOfTheContainer = false;
        $this->previousSourceCallsCount = 0;
        $this->newSourceCallsCount = 0;
        $this->saveResponseStatusCode = null;
        $this->statusRightAfterTheSave = self::NOT_READ;
    }

    protected function tearDown(): void
    {
        if ($this->usesThePoolOfTheContainer) {
            $this->clearThePoolOfTheContainer();
        }

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testObjectSavedWhileARefreshIsInFlightReadsNoPositionReceivedUntilTheNextVisit(): void
    {
        $this->assertSame(
            self::STATE_OF_AN_OBJECT_SAVED_WITH_A_NEW_SOURCE,
            $this->saveTheObjectAndReadItsState(adminSavesWhileTheRefreshIsInFlight: true),
        );
    }

    public function testControlObjectSavedOnceTheRefreshEndedReadsNoPositionReceivedUntilTheNextVisit(): void
    {
        $this->assertSame(
            self::STATE_OF_AN_OBJECT_SAVED_WITH_A_NEW_SOURCE,
            $this->saveTheObjectAndReadItsState(adminSavesWhileTheRefreshIsInFlight: false),
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function providePreviousSourceHttpStatusCodes(): array
    {
        return [
            'the previous source fails' => [500],
            'the previous source answers' => [200],
        ];
    }

    #[DataProvider('providePreviousSourceHttpStatusCodes')]
    public function testAnswerOfARefreshInFlightIsNotRecordedAfterTheForgetOfTheSave(int $previousSourceHttpStatusCode): void
    {
        $this->geolocatedObjectsPool = new ArrayAdapter();
        $statusStore = new GeolocationSourceStatusStore($this->geolocatedObjectsPool, new NullLogger(), new Clock());
        $statusStore->recordFailure(self::MAP_NAME, self::OBJECT_NAME, new DateTimeImmutable('-2 days'), GeolocationSourceFailure::Unreachable, null, new DateTimeImmutable('-2 days'));
        $statusBeforeTheRefresh = $this->describeStatus($statusStore->find(self::MAP_NAME, self::OBJECT_NAME));

        $mapConfigurationSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
        $mapConfigurationSource->replaceMapConfigurations([self::MAP]);

        $sourceHttpClient = new MockHttpClient(function () use ($statusStore, $previousSourceHttpStatusCode): MockResponse {
            ++$this->previousSourceCallsCount;

            $answerReadWhileTheRequestIsInFlight = (function () use ($statusStore): Generator {
                $statusStore->forget(self::MAP_NAME, self::OBJECT_NAME);
                $statusStore->forget(self::MAP_NAME, self::OBJECT_NAME);
                $this->statusRightAfterTheSave = $this->describeStatus($statusStore->find(self::MAP_NAME, self::OBJECT_NAME));

                yield json_encode(['lat' => 48.1, 'lng' => 2.1], JSON_THROW_ON_ERROR);
            })();

            return new MockResponse($answerReadWhileTheRequestIsInFlight, ['http_code' => $previousSourceHttpStatusCode]);
        });

        $mapLive = $this->buildMapLive($mapConfigurationSource, $sourceHttpClient, new NullLogger(), self::MAP_NAME);
        $this->openMapPage($mapLive);

        $this->assertSame(
            [
                'state before the refresh' => 'Injoignable depuis 2 j',
                'calls to the previous source' => 1,
                'state right after the forget of the save' => self::NO_STATUS,
                'state once the refresh in flight ended' => self::NO_STATUS,
            ],
            [
                'state before the refresh' => $statusBeforeTheRefresh,
                'calls to the previous source' => $this->previousSourceCallsCount,
                'state right after the forget of the save' => $this->statusRightAfterTheSave,
                'state once the refresh in flight ended' => $this->describeStatus($statusStore->find(self::MAP_NAME, self::OBJECT_NAME)),
            ],
        );
    }

    /**
     * The public refresh runs on the MapLive service of the container, outside any HTTP request: the administrator and the visitor
     * are two processes in production, and a request of the administration nested in a stateless public request is refused in debug mode.
     *
     * @return array<string, int|string|null>
     */
    private function saveTheObjectAndReadItsState(bool $adminSavesWhileTheRefreshIsInFlight): array
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP], keepKernelBetweenRequests: true);
        $this->usesThePoolOfTheContainer = true;
        $this->clearThePoolOfTheContainer();
        $objectsUrl = '/admin/maps/' . self::MAP_NAME . '/objects';

        $editCrawler = $client->request('GET', sprintf('%s/%d/edit', $objectsUrl, $this->fetchObjectId()));
        self::assertResponseIsSuccessful();
        $editForm = $editCrawler->selectButton("Enregistrer l'objet")->form();
        $editForm['geolocated_object[url]'] = self::NEW_SOURCE_URL;

        $saveTheObject = function () use ($client, $editForm): void {
            $client->submit($editForm);
            $this->saveResponseStatusCode = $client->getResponse()->getStatusCode();
            $this->statusRightAfterTheSave = $this->describeStatus($this->findStatusInThePoolOfTheContainer());
        };

        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);
        $programmableHttpClient->respondWith(function (string $method, string $url) use ($saveTheObject, $adminSavesWhileTheRefreshIsInFlight): MockResponse {
            if (str_starts_with($url, self::NEW_SOURCE_URL)) {
                ++$this->newSourceCallsCount;

                return new MockResponse(json_encode(['lat' => 48.1, 'lng' => 2.1], JSON_THROW_ON_ERROR));
            }

            ++$this->previousSourceCallsCount;
            $answerReadWhileTheRequestIsInFlight = (static function () use ($saveTheObject, $adminSavesWhileTheRefreshIsInFlight): Generator {
                if ($adminSavesWhileTheRefreshIsInFlight) {
                    $saveTheObject();
                }

                yield 'The previous source is down.';
            })();

            return new MockResponse($answerReadWhileTheRequestIsInFlight, ['http_code' => 500]);
        });

        $this->refreshThePublicPage();

        if (!$adminSavesWhileTheRefreshIsInFlight) {
            $saveTheObject();
        }
        $previousSourceCallsCount = $this->previousSourceCallsCount;
        $newSourceCallsCountBeforeTheListIsRead = $this->newSourceCallsCount;
        $this->assertSame(303, $this->saveResponseStatusCode, 'The save of the object did not succeed, so the scenario did not run.');

        $listCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $objectState = $listCrawler->filter('[data-geolocated-object-source-state]');
        $this->assertCount(1, $objectState);
        $flashMessage = preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $listCrawler->filter('.flash-message')->text());
        $objectStateText = $objectState->text();
        $objectStateClass = $objectState->attr('class');

        $mapListCrawler = $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $mapSourcesState = $mapListCrawler->filter('table.map-list [data-map-sources-state]')->text();

        $this->refreshThePublicPage();
        $objectStateAfterTheNextPublicRefresh = $client->request('GET', $objectsUrl)->filter('[data-geolocated-object-source-state]')->text();

        return [
            'answer of the save' => $this->saveResponseStatusCode,
            'URL stored after the save' => (string) $this->getDatabaseConnection()->fetchOne('SELECT url FROM geolocated_object_definition WHERE name = ?', [self::OBJECT_NAME]),
            'state right after the forget of the save' => $this->statusRightAfterTheSave,
            'calls to the previous source' => $previousSourceCallsCount,
            'calls to the new source before the list is read' => $newSourceCallsCountBeforeTheListIsRead,
            'flash message' => $flashMessage,
            'state of the object in the list' => $objectStateText,
            'class of the state of the object' => $objectStateClass,
            'sources of the map in /admin' => $mapSourcesState,
            'state of the object after the next public refresh' => $objectStateAfterTheNextPublicRefresh,
        ];
    }

    private function refreshThePublicPage(): void
    {
        $mapLive = static::getContainer()->get(MapLive::class);
        $this->assertInstanceOf(MapLive::class, $mapLive);
        $mapLive->mapName = self::MAP_NAME;

        $this->openMapPage($mapLive);
    }

    private function describeStatus(?GeolocationSourceStatus $status): string
    {
        if (null === $status) {
            return self::NO_STATUS;
        }

        $segmentTexts = array_map(
            static fn (SourceStateTextSegment $segment): string => $segment->text,
            new GeolocationSourceStatusDescriber()->describeInFrenchSegments($status, new DateTimeImmutable()),
        );

        return implode('', $segmentTexts);
    }

    private function findStatusInThePoolOfTheContainer(): ?GeolocationSourceStatus
    {
        $statusStore = static::getContainer()->get(GeolocationSourceStatusStore::class);
        $this->assertInstanceOf(GeolocationSourceStatusStore::class, $statusStore);

        return $statusStore->find(self::MAP_NAME, self::OBJECT_NAME);
    }

    private function fetchObjectId(): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [self::OBJECT_NAME]);
    }

    private function clearThePoolOfTheContainer(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();
    }
}
