<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\DomCrawler\Crawler;

/**
 * For WebTestCase classes: reads the props of the LiveComponent of a page.
 */
trait LivePropsExtractionTrait
{
    /**
     * @return array<string, mixed>
     */
    protected function extractLiveProps(Crawler $crawler): array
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
