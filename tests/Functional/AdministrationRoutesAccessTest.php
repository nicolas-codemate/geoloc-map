<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

class AdministrationRoutesAccessTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const array ROUTES_OPEN_WITHOUT_SESSION = ['admin_login', 'admin_setup'];

    private const array ROUTE_PARAMETER_VALUES = [
        'backupId' => '20261206T100000.000000Z-modification-2maps',
        'mapName' => 'fleet',
        'objectId' => '1',
        'path' => 'unknown/page',
        'position' => '1',
    ];

    public function testEveryRouteSendsAnAnonymousVisitorToTheLoginPage(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        foreach ($this->listProtectedRequests() as [$httpMethod, $path]) {
            $client->request($httpMethod, $path);

            self::assertResponseRedirects('/admin/login', message: $httpMethod . ' ' . $path);
        }
    }

    public function testEveryRouteAnswersNotFoundInJsonMode(): void
    {
        $this->useTemporarySqliteDatabase('json');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        foreach ($this->listProtectedRequests() as [$httpMethod, $path]) {
            $client->request($httpMethod, $path);

            self::assertResponseStatusCodeSame(404, $httpMethod . ' ' . $path);
        }
    }

    /**
     * @return list<array{string, string}> the HTTP method and the path of each request
     */
    private function listProtectedRequests(): array
    {
        $router = static::getContainer()->get('router');
        $this->assertInstanceOf(RouterInterface::class, $router);
        $administrationRoutes = array_filter(
            $router->getRouteCollection()->all(),
            static fn (Route $route): bool => 1 === preg_match('~^/admin(?:/|\z)~', $route->getPath()),
        );
        foreach (self::ROUTES_OPEN_WITHOUT_SESSION as $openRouteName) {
            $this->assertArrayHasKey($openRouteName, $administrationRoutes);
            unset($administrationRoutes[$openRouteName]);
        }
        $this->assertArrayHasKey('admin_map_list', $administrationRoutes);

        $protectedRequests = [];
        foreach ($administrationRoutes as $routeName => $route) {
            $routeParameters = [];
            foreach ($route->compile()->getPathVariables() as $parameterName) {
                $this->assertArrayHasKey($parameterName, self::ROUTE_PARAMETER_VALUES, sprintf('Give a value to the parameter "%s" of the route "%s".', $parameterName, $routeName));
                $routeParameters[$parameterName] = self::ROUTE_PARAMETER_VALUES[$parameterName];
            }
            $path = $router->generate($routeName, $routeParameters);
            foreach ($route->getMethods() ?: ['GET', 'POST'] as $httpMethod) {
                $protectedRequests[] = [$httpMethod, $path];
            }
        }

        return $protectedRequests;
    }
}
