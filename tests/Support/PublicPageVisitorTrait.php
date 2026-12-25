<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * For WebTestCase classes whose administration client keeps its kernel between requests.
 */
trait PublicPageVisitorTrait
{
    use InteractsWithLiveComponents;

    private function createVisitorClient(KernelBrowser $client): KernelBrowser
    {
        $visitorClient = new KernelBrowser($client->getKernel());
        $visitorClient->disableReboot();

        return $visitorClient;
    }

    private function refreshPublicPage(KernelBrowser $client, string $mapName = 'fleet'): TestLiveComponent
    {
        $publicPage = $this->createLiveComponent('MapLive', ['mapName' => $mapName], $this->createVisitorClient($client));
        $publicPage->call('refreshMap');

        return $publicPage;
    }
}
