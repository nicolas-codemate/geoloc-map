<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\DomCrawler\Crawler;

trait ImportmapReadingTrait
{
    /**
     * @return array<string, string> the URL of each import, keyed by its name
     */
    private function readImportmapImports(Crawler $crawler): array
    {
        $importmap = json_decode($crawler->filter('script[type="importmap"]')->text(null, false), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($importmap);
        $this->assertIsArray($importmap['imports']);

        return $importmap['imports'];
    }
}
