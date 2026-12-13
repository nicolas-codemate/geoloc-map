<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\FrenchHolidayCalculator;
use App\Service\GeolocationSourceStatusStore;
use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationSourceInterface;
use App\Service\MapDefinitionConverter;
use App\Service\MapScheduleStateCalculator;
use App\Service\MapScheduleStateDescriber;
use App\Service\PivotMapConfigurationValidator;
use App\Twig\Components\MapLive;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * For KernelTestCase classes: call useClearedGeolocatedObjectsPool() in setUp() after booting the kernel. The trait clears the pool again in tearDown().
 */
trait MapLiveBuildingTrait
{
    private const string FIRST_SOURCE_URL = 'https://a.test/position';
    private const float FIRST_SOURCE_LATITUDE = 48.1;
    private const string SECOND_SOURCE_URL = 'https://b.test/position';
    private const float SECOND_SOURCE_LATITUDE = 45.7;
    private const float LATITUDE_TOLERANCE = 0.0001;

    private CacheItemPoolInterface $geolocatedObjectsPool;

    protected function useClearedGeolocatedObjectsPool(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $this->geolocatedObjectsPool = $geolocatedObjectsPool;
        $this->geolocatedObjectsPool->clear();
    }

    protected function tearDown(): void
    {
        $this->geolocatedObjectsPool->clear();

        parent::tearDown();
    }

    protected function answerWithThePositionOfTheRequestedSource(string $requestedUrl): MockResponse
    {
        $position = self::SECOND_SOURCE_URL === $requestedUrl
            ? ['lat' => self::SECOND_SOURCE_LATITUDE, 'lng' => 4.8]
            : ['lat' => self::FIRST_SOURCE_LATITUDE, 'lng' => 2.1];

        return new MockResponse(json_encode($position, JSON_THROW_ON_ERROR));
    }

    protected function buildMapLive(MapConfigurationSourceInterface $mapConfigurationSource, HttpClientInterface $sourceHttpClient, LoggerInterface $logger, string $mapName): MapLive
    {
        $mapConfigBuilder = $this->buildMapConfigBuilder($mapConfigurationSource, $sourceHttpClient, $logger);

        $mapLive = new MapLive($mapConfigBuilder, $this->buildMapScheduleStateCalculator($mapConfigBuilder), new MapScheduleStateDescriber(), $logger, $this->geolocatedObjectsPool, new GeolocationSourceStatusStore($this->geolocatedObjectsPool, $logger, new Clock()));
        $mapLive->mapName = $mapName;

        return $mapLive;
    }

    protected function buildMapConfigBuilder(MapConfigurationSourceInterface $mapConfigurationSource, HttpClientInterface $sourceHttpClient, LoggerInterface $logger): MapConfigBuilder
    {
        return new MapConfigBuilder(
            $mapConfigurationSource,
            $sourceHttpClient,
            new FrenchHolidayCalculator(),
            $logger,
            new PivotMapConfigurationValidator(Validation::createValidator()),
            new Clock(),
        );
    }

    /**
     * The calculator of the administration pages, on the pool of the built MapLive components.
     */
    protected function buildMapScheduleStateCalculator(MapConfigBuilder $mapConfigBuilder): MapScheduleStateCalculator
    {
        return new MapScheduleStateCalculator($mapConfigBuilder, new MapDefinitionConverter(), new FrenchHolidayCalculator(), $this->geolocatedObjectsPool);
    }

    /**
     * What the browser does when the page is shown: the first render, then the first positions request.
     */
    protected function openMapPage(MapLive $mapLive): void
    {
        $mapLive->getMap();
        $mapLive->refreshMap();
    }

    /**
     * @return list<string>
     */
    protected function getMarkerIds(MapLive $mapLive): array
    {
        return array_column($mapLive->getMap()->toArray()['markers'], 'id');
    }
}
