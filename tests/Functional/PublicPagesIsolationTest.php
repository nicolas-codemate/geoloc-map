<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class PublicPagesIsolationTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testMapPageSendsNoCookieAndStaysFrameable(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertResponseNotHasHeader('X-Frame-Options');
        self::assertResponseNotHasHeader('Content-Security-Policy');
        $this->assertSame([], $client->getCookieJar()->all());
    }

    public function testLiveComponentRefreshSendsNoCookie(): void
    {
        $client = static::createClient();

        $refreshResponse = $this->createLiveComponent('MapLive', ['mapName' => 'test_map_always_open'], $client)
            ->call('refreshMap')
            ->response();

        $this->assertSame(200, $refreshResponse->getStatusCode());
        $this->assertSame([], $refreshResponse->headers->getCookies());
        $this->assertFalse($refreshResponse->headers->has('Set-Cookie'));
        $this->assertSame([], $client->getCookieJar()->all());
    }
}
