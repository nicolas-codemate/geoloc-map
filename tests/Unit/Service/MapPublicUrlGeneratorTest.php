<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Controller\MapController;
use App\Service\MapPublicUrlGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class MapPublicUrlGeneratorTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function mapNameRefusedByTheRouterProvider(): iterable
    {
        yield 'single dot' => ['.'];
        yield 'double dot' => ['..'];
        yield 'slash inside the name' => ['a/b'];
    }

    #[DataProvider('mapNameRefusedByTheRouterProvider')]
    public function testItReturnsNullForAMapNameTheRouterRefuses(string $mapName): void
    {
        $publicUrlGenerator = new MapPublicUrlGenerator($this->buildStrictUrlGenerator());

        $this->assertNull($publicUrlGenerator->generateOrNull($mapName));
    }

    public function testItReturnsTheAbsolutePublicUrlOfAValidMapName(): void
    {
        $publicUrlGenerator = new MapPublicUrlGenerator($this->buildStrictUrlGenerator());

        $this->assertSame('http://localhost/fleet', $publicUrlGenerator->generateOrNull('fleet'));
    }

    private function buildStrictUrlGenerator(): UrlGenerator
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add('map', new Route('/{mapName}', [], ['mapName' => MapController::MAP_NAME_ROUTE_REQUIREMENT]));

        $urlGenerator = new UrlGenerator($routeCollection, new RequestContext());
        $urlGenerator->setStrictRequirements(true);

        return $urlGenerator;
    }
}
