<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

trait PublicMapPageAfterManualClosureTrait
{
    use InteractsWithLiveComponents;

    private const string FRIDAY_AT_NOON = '2025-06-13 12:00:00';

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    private function openPublicPage(KernelBrowser $client): object
    {
        $visitorClient = new KernelBrowser($client->getKernel());

        return $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient)->call('refreshMap')->component();
    }
}
