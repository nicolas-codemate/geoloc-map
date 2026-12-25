<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\BackupEmailInstanceName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BackupEmailInstanceNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function serverNameProvider(): iterable
    {
        yield 'url with a scheme' => ['https://carte.example.fr', 'carte.example.fr'];
        yield 'host with a port and a second address' => ['carte.example.fr:443, php:80', 'carte.example.fr'];
        yield 'host and a second address' => ['localhost, php:80', 'localhost'];
        yield 'addresses separated by a space' => ['carte.example.fr php:80', 'carte.example.fr'];
        yield 'url with a path' => ['https://carte.example.fr:8443/admin', 'carte.example.fr'];
        yield 'ipv6 address with a port' => ['[::1]:443', '[::1]'];
        yield 'wildcard host' => ['*.example.fr', '*.example.fr'];
    }

    #[DataProvider('serverNameProvider')]
    public function testTakesTheHostOfTheFirstServerAddress(string $serverName, string $expectedInstanceName): void
    {
        $this->assertSame($expectedInstanceName, (new BackupEmailInstanceName($serverName))->resolve());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableServerNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'only a port' => [':80'];
        yield 'scheme without host' => ['http://'];
        yield 'garbage' => ['@@%%'];
        yield 'host with a forbidden character' => ['carte;example.fr'];
    }

    #[DataProvider('unusableServerNameProvider')]
    public function testFallsBackToTheHostNameOfTheServer(string $serverName): void
    {
        $this->assertSame((string) gethostname(), (new BackupEmailInstanceName($serverName))->resolve());
    }

    public function testReadsTheProcessEnvironmentRatherThanTheHostOfTheRequest(): void
    {
        $serverNameBeforeTest = getenv('SERVER_NAME');
        $serverSuperglobalBeforeTest = $_SERVER['SERVER_NAME'] ?? null;
        putenv('SERVER_NAME=carte.example.fr:443, php:80');
        $_SERVER['SERVER_NAME'] = 'php';

        try {
            $this->assertSame('carte.example.fr', BackupEmailInstanceName::fromProcessEnvironment()->resolve());
        } finally {
            putenv(false === $serverNameBeforeTest ? 'SERVER_NAME' : 'SERVER_NAME=' . $serverNameBeforeTest);
            if (null === $serverSuperglobalBeforeTest) {
                unset($_SERVER['SERVER_NAME']);
            } else {
                $_SERVER['SERVER_NAME'] = $serverSuperglobalBeforeTest;
            }
        }
    }
}
