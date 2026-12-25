<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

trait PublicMapPageAfterManualClosureTrait
{
    use GeolocatedObjectsPoolCleanupTrait;
    use InteractsWithLiveComponents;

    private const string FRIDAY_AT_NOON = '2025-06-13 12:00:00';

    private function openPublicPage(KernelBrowser $client): object
    {
        $visitorClient = new KernelBrowser($client->getKernel());

        return $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient)->call('refreshMap')->component();
    }
}
