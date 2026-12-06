<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\SecretQueryParameterKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SecretQueryParameterKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function keyProvider(): iterable
    {
        yield 'key' => ['key', true];
        yield 'api_key' => ['api_key', true];
        yield 'ApiKey in mixed case' => ['ApiKey', true];
        yield 'apikey in upper case' => ['APIKEY', true];
        yield 'access_token' => ['access_token', true];
        yield 'secret' => ['client_secret', true];
        yield 'password' => ['Password', true];
        yield 'auth' => ['auth', true];
        yield 'author contains auth' => ['author', true];
        yield 'keyboard contains key' => ['keyboard', true];
        yield 'device_id' => ['device_id', false];
        yield 'units' => ['units', false];
        yield 'limit' => ['limit', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('keyProvider')]
    public function testKeyIsSecretWhenItContainsOneOfTheFiveWords(string $key, bool $expectedSecret): void
    {
        $this->assertSame($expectedSecret, SecretQueryParameterKey::matches($key));
    }
}
