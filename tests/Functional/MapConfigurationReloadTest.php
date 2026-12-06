<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Model\MapConfig;
use App\Tests\Support\MutableMapConfigurationSource;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class MapConfigurationReloadTest extends WebTestCase
{
    public function testConfigurationChangeShowsAtTheNextRequestOfTheSameKernel(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $crawler = $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $this->extractLiveProps($crawler)['customMessage']);

        $mutableSource = static::getContainer()->get(MutableMapConfigurationSource::class);
        $this->assertInstanceOf(MutableMapConfigurationSource::class, $mutableSource);
        $mapConfiguration = $mutableSource->findByMapName('test_map_always_open');
        $this->assertNotNull($mapConfiguration);
        $mapConfiguration['custom_message'] = 'Message modifié sans redémarrage';
        $mutableSource->replaceMapConfigurations([$mapConfiguration]);

        $crawler = $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
        $this->assertSame('Message modifié sans redémarrage', $this->extractLiveProps($crawler)['customMessage']);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractLiveProps(Crawler $crawler): array
    {
        $liveComponent = $crawler->filter('[data-live-props-value]');
        $this->assertCount(1, $liveComponent, 'Expected exactly one LiveComponent');

        $propsJson = $liveComponent->attr('data-live-props-value');
        $this->assertNotNull($propsJson, 'data-live-props-value should not be null');

        $props = json_decode($propsJson, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($props);

        return $props;
    }
}
