<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

class TrustedProxiesTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string PROXY_ADDRESS = '192.0.2.10';
    private const string CLIENT_ADDRESS = '203.0.113.7';

    /** @var array<string> */
    private array $trustedProxiesBeforeTest = [];

    private int $trustedHeaderSetBeforeTest = -1;

    protected function setUp(): void
    {
        $this->trustedProxiesBeforeTest = Request::getTrustedProxies();
        $this->trustedHeaderSetBeforeTest = Request::getTrustedHeaderSet();
        Request::setTrustedProxies([], -1);

        $this->useTemporarySqliteDatabase();
        $this->removeTrustedProxiesEnvironmentValues();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
        Request::setTrustedProxies($this->trustedProxiesBeforeTest, $this->trustedHeaderSetBeforeTest);
    }

    public function testTrustedProxiesGivesTheForwardedClientAddress(): void
    {
        $this->replaceTrustedProxiesEnvironmentValue(self::PROXY_ADDRESS);
        self::bootKernel();

        $this->assertSame(self::CLIENT_ADDRESS, $this->createRequestForwardedByTheProxy()->getClientIp());
    }

    public function testSymfonyTrustedProxiesIsReadWhenTrustedProxiesIsNotSet(): void
    {
        $this->replaceSymfonyTrustedProxiesEnvironmentValue(self::PROXY_ADDRESS);
        self::bootKernel();

        $this->assertSame(self::CLIENT_ADDRESS, $this->createRequestForwardedByTheProxy()->getClientIp());
    }

    public function testPrivateSubnetsKeywordTrustsAProxyOnAPrivateNetwork(): void
    {
        $this->replaceTrustedProxiesEnvironmentValue('PRIVATE_SUBNETS');
        self::bootKernel();

        $this->assertSame(self::CLIENT_ADDRESS, $this->createRequestForwardedByTheProxy('10.0.0.2')->getClientIp());
    }

    public function testNoProxyIsTrustedByDefault(): void
    {
        self::bootKernel();

        $this->assertSame(self::PROXY_ADDRESS, $this->createRequestForwardedByTheProxy()->getClientIp());
    }

    private function createRequestForwardedByTheProxy(string $proxyAddress = self::PROXY_ADDRESS): Request
    {
        return Request::create('/admin/login', server: [
            'REMOTE_ADDR' => $proxyAddress,
            'HTTP_X_FORWARDED_FOR' => self::CLIENT_ADDRESS,
        ]);
    }

    private function removeTrustedProxiesEnvironmentValues(): void
    {
        foreach (['TRUSTED_PROXIES', 'SYMFONY_TRUSTED_PROXIES'] as $variableName) {
            unset($_ENV[$variableName], $_SERVER[$variableName]);
            putenv($variableName);
        }
    }
}
