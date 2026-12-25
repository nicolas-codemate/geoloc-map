<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Model\MapConfig;
use App\Tests\Support\LivePropsExtractionTrait;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Tests\Support\TypedServiceTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class MapConfigurationReloadTest extends WebTestCase
{
    use LivePropsExtractionTrait;
    use TypedServiceTrait;

    public function testConfigurationChangeShowsAtTheNextRequestOfTheSameKernel(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $crawler = $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $this->extractLiveProps($crawler)['customMessage']);

        $mutableSource = $this->getService(MutableMapConfigurationSource::class);
        $mapConfiguration = $mutableSource->findByMapName('test_map_always_open');
        $this->assertNotNull($mapConfiguration);
        $mapConfiguration['custom_message'] = 'Message modifié sans redémarrage';
        $mutableSource->replaceMapConfigurations([$mapConfiguration]);

        $crawler = $client->request('GET', '/test_map_always_open');
        self::assertResponseIsSuccessful();
        $this->assertSame('Message modifié sans redémarrage', $this->extractLiveProps($crawler)['customMessage']);
    }
}
