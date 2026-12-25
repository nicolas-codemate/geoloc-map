<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Router;

class RouterStrictRequirementsTest extends KernelTestCase
{
    public function testTheRouterRefusesInvalidParametersWithoutDebugMode(): void
    {
        self::bootKernel(['debug' => false]);

        $router = static::getContainer()->get('router');

        $this->assertInstanceOf(Router::class, $router);
        $this->assertTrue($router->getOption('strict_requirements'));
    }
}
