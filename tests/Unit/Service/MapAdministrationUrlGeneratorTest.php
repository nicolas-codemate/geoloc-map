<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\MapAdministrationUrlGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class MapAdministrationUrlGeneratorTest extends TestCase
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
        $administrationUrlGenerator = new MapAdministrationUrlGenerator($this->buildStrictUrlGenerator());

        $this->assertNull($administrationUrlGenerator->generateEditUrlOrNull($mapName));
    }

    public function testItReturnsTheEditPathOfAValidMapName(): void
    {
        $administrationUrlGenerator = new MapAdministrationUrlGenerator($this->buildStrictUrlGenerator());

        $this->assertSame('/admin/maps/fleet/edit', $administrationUrlGenerator->generateEditUrlOrNull('fleet'));
    }

    private function buildStrictUrlGenerator(): UrlGenerator
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add('admin_map_edit', new Route(
            '/admin/maps/{mapName}/edit',
            [],
            ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT],
        ));

        $urlGenerator = new UrlGenerator($routeCollection, new RequestContext());
        $urlGenerator->setStrictRequirements(true);

        return $urlGenerator;
    }
}
