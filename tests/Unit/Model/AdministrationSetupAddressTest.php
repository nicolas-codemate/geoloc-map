<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\AdministrationSetupAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AdministrationSetupAddressTest extends TestCase
{
    private const string TOKEN = 'Kq3v_8xYtZ2-pLmN0aBcDeFgHiJkLmNoPqRsTuVwXyZ';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function serverNameWithHostProvider(): iterable
    {
        yield 'host and a second address' => ['localhost, php:80', 'https://localhost'];
        yield 'url with the https scheme' => ['https://carte.example.com', 'https://carte.example.com'];
        yield 'host with the http port' => ['carte.example.com:80', 'https://carte.example.com'];
        yield 'url with the http scheme' => ['http://carte.example.com', 'https://carte.example.com'];
        yield 'host with the https port' => ['carte.example.com:443, php:80', 'https://carte.example.com'];
        yield 'host with another port' => ['carte.example.com:8443', 'https://carte.example.com:8443'];
        yield 'url with another port and a path' => ['https://carte.example.com:8443/admin', 'https://carte.example.com:8443'];
        yield 'ipv6 address with a port' => ['[::1]:8443', 'https://[::1]:8443'];
    }

    #[DataProvider('serverNameWithHostProvider')]
    public function testTakesTheHostOfTheFirstServerAddressWithTheHttpsScheme(string $serverName, string $expectedOrigin): void
    {
        $setupAddress = AdministrationSetupAddress::build($serverName, self::TOKEN);

        $this->assertSame($expectedOrigin . '/admin/setup?token=' . self::TOKEN, $setupAddress->url);
        $this->assertFalse($setupAddress->usesHostPlaceholder);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function serverNameWithoutHostProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'only a port' => [':80'];
        yield 'http scheme and a port' => ['http://:80'];
        yield 'wildcard host' => ['*.example.com'];
        yield 'wildcard host with a port' => ['*.example.com:8443'];
    }

    #[DataProvider('serverNameWithoutHostProvider')]
    public function testUsesThePlaceholderWhenTheServerNameHoldsNoHost(string $serverName): void
    {
        $setupAddress = AdministrationSetupAddress::build($serverName, self::TOKEN);

        $this->assertSame('https://YOUR-DOMAIN/admin/setup?token=' . self::TOKEN, $setupAddress->url);
        $this->assertTrue($setupAddress->usesHostPlaceholder);
    }
}
