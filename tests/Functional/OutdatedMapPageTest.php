<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\MapPageVersion;
use App\Tests\Support\LivePropsExtractionTrait;
use App\Tests\Support\MutableMapConfigurationSource;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

class OutdatedMapPageTest extends WebTestCase
{
    use LivePropsExtractionTrait;

    private const MAP_NAME = 'test_map_always_open';
    private const REFUSED_CHECKSUM = 'checksum-of-another-version';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testThePageAndItsRefreshCarryTheSameVersion(): void
    {
        $crawler = $this->client->request('GET', '/' . self::MAP_NAME);
        self::assertResponseIsSuccessful();
        $pageVersion = $crawler->filter('meta[name="geoloc-map-version"]')->attr('content');
        $this->assertNotSame('', (string) $pageVersion);
        self::assertResponseHeaderSame(MapPageVersion::HEADER_NAME, (string) $pageVersion);

        $this->refreshMap($this->extractLiveProps($crawler));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame(MapPageVersion::HEADER_NAME, (string) $pageVersion);
    }

    public function testThePageAsksTurboForAFullReload(): void
    {
        $crawler = $this->client->request('GET', '/' . self::MAP_NAME);

        $this->assertSame('reload', $crawler->filter('meta[name="turbo-visit-control"]')->attr('content'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function outdatedPagePropsProvider(): iterable
    {
        yield 'no height' => [['height' => null], '/' . self::MAP_NAME];
        yield 'a height' => [['height' => 300], '/' . self::MAP_NAME . '?height=300'];
        yield 'a height out of range' => [['height' => 10001], '/' . self::MAP_NAME];
        yield 'a height that is not a number' => [['height' => '300&next=https://evil.example'], '/' . self::MAP_NAME];
        yield 'a height in a list' => [['height' => [300]], '/' . self::MAP_NAME];
        yield 'no checksum at all' => [['@checksum' => null], '/' . self::MAP_NAME];
        yield 'an unknown value left by another version' => [['removedProp' => 'https://evil.example'], '/' . self::MAP_NAME];
    }

    /**
     * @param array<string, mixed> $changedProps
     */
    #[DataProvider('outdatedPagePropsProvider')]
    public function testARefusedPageIsSentBackToItsMap(array $changedProps, string $expectedLocation): void
    {
        $this->refreshMap(['mapName' => self::MAP_NAME, '@checksum' => self::REFUSED_CHECKSUM, ...$changedProps]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Live-Redirect', '1');
        self::assertResponseHeaderSame('Location', $expectedLocation);
        self::assertResponseHasHeader(MapPageVersion::HEADER_NAME);
    }

    public function testAnOutdatedPageIsNotLoggedAsAProblem(): void
    {
        $requestLogHandler = new TestHandler();
        $requestLogger = static::getContainer()->get('monolog.logger.request');
        $this->assertInstanceOf(Logger::class, $requestLogger);
        $requestLogger->pushHandler($requestLogHandler);

        $this->refreshMap(['mapName' => self::MAP_NAME, '@checksum' => self::REFUSED_CHECKSUM]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertFalse($requestLogHandler->hasWarningRecords());
        $this->assertFalse($requestLogHandler->hasErrorRecords());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nameOfNoMapProvider(): iterable
    {
        yield 'unknown map' => ['no_such_map'];
        yield 'another site' => ['//evil.example'];
        yield 'another site with its scheme' => ['https://evil.example'];
        yield 'the administration' => ['admin'];
        yield 'empty' => [''];
        yield 'missing' => [null];
        yield 'a list' => [[self::MAP_NAME]];
    }

    #[DataProvider('nameOfNoMapProvider')]
    public function testARefusedPageOfNoServedMapIsNotRedirected(mixed $mapName): void
    {
        $this->refreshMap(['mapName' => $mapName, '@checksum' => self::REFUSED_CHECKSUM]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertResponseNotHasHeader('Location');
        self::assertResponseHasHeader(MapPageVersion::HEADER_NAME);
    }

    public function testAMapNamedLikeTheAdministrationIsNotRedirectedToIt(): void
    {
        $mutableSource = static::getContainer()->get(MutableMapConfigurationSource::class);
        $this->assertInstanceOf(MutableMapConfigurationSource::class, $mutableSource);
        $mutableSource->replaceMapConfigurations([['mapName' => 'admin']]);

        $this->refreshMap(['mapName' => 'admin', '@checksum' => self::REFUSED_CHECKSUM]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertResponseNotHasHeader('Location');
    }

    /**
     * @param array<string, mixed> $props
     */
    private function refreshMap(array $props): void
    {
        $this->client->request(
            'POST',
            '/_components/MapLive/refreshMap',
            ['data' => json_encode(['props' => $props, 'updated' => []], JSON_THROW_ON_ERROR)],
            server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );
    }
}
