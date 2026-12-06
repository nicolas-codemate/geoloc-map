<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\AdministratorLoginRateLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class AdministratorLoginRateLimiterTest extends TestCase
{
    private const string CLIENT_ADDRESS = '198.51.100.33';
    private const int MAXIMUM_ATTEMPTS = 5;

    private RateLimiterFactoryInterface $limiterFactory;
    private AdministratorLoginRateLimiter $administratorLoginRateLimiter;

    /** @var list<string|null> */
    private array $createdLimiterKeys = [];

    protected function setUp(): void
    {
        $this->limiterFactory = new RateLimiterFactory(
            ['id' => 'administrator_login', 'policy' => 'fixed_window', 'limit' => self::MAXIMUM_ATTEMPTS, 'interval' => '15 minutes'],
            new InMemoryStorage(),
        );
        $this->administratorLoginRateLimiter = new AdministratorLoginRateLimiter($this->createKeyRecordingLimiterFactory());
    }

    public function testDistinctUsernamesFromOneAddressShareOneLimit(): void
    {
        for ($attemptNumber = 1; $attemptNumber <= self::MAXIMUM_ATTEMPTS; ++$attemptNumber) {
            $loginRequest = $this->createLoginRequest(self::CLIENT_ADDRESS, 'username ' . $attemptNumber);
            $this->assertTrue($this->administratorLoginRateLimiter->consume($loginRequest)->isAccepted());
        }

        $refusedLoginRequest = $this->createLoginRequest(self::CLIENT_ADDRESS, 'one more username');

        $this->assertFalse($this->administratorLoginRateLimiter->consume($refusedLoginRequest)->isAccepted());
    }

    public function testDistinctUsernamesFromOneAddressCreateOneLimiterKey(): void
    {
        for ($usernameNumber = 1; $usernameNumber <= 300; ++$usernameNumber) {
            $this->administratorLoginRateLimiter->consume($this->createLoginRequest(self::CLIENT_ADDRESS, 'username ' . $usernameNumber));
        }

        $this->assertSame([self::CLIENT_ADDRESS], array_values(array_unique($this->createdLimiterKeys)));
    }

    public function testAnotherAddressKeepsItsOwnLimit(): void
    {
        $this->consumeEveryAttempt(self::CLIENT_ADDRESS);

        $loginRequestFromAnotherAddress = $this->createLoginRequest('198.51.100.34', 'admin');

        $this->assertTrue($this->administratorLoginRateLimiter->consume($loginRequestFromAnotherAddress)->isAccepted());
    }

    public function testIpv6AddressesOfOneNetworkShareOneLimit(): void
    {
        $this->consumeEveryAttempt('2001:db8:1:2::1');

        $loginRequestFromTheSameNetwork = $this->createLoginRequest('2001:db8:1:2:aaaa:bbbb:cccc:dddd', 'admin');
        $loginRequestFromAnotherNetwork = $this->createLoginRequest('2001:db8:1:3::1', 'admin');

        $this->assertFalse($this->administratorLoginRateLimiter->consume($loginRequestFromTheSameNetwork)->isAccepted());
        $this->assertTrue($this->administratorLoginRateLimiter->consume($loginRequestFromAnotherNetwork)->isAccepted());
    }

    public function testRequestsWithoutAddressShareOneLimit(): void
    {
        $this->consumeEveryAttempt(null);

        $loginRequestWithoutAddress = $this->createLoginRequest(null, 'admin');

        $this->assertFalse($this->administratorLoginRateLimiter->consume($loginRequestWithoutAddress)->isAccepted());
    }

    public function testResetGivesTheAttemptsBackToTheAddress(): void
    {
        $this->consumeEveryAttempt(self::CLIENT_ADDRESS);
        $loginRequest = $this->createLoginRequest(self::CLIENT_ADDRESS, 'admin');

        $this->administratorLoginRateLimiter->reset($loginRequest);

        $this->assertTrue($this->administratorLoginRateLimiter->consume($loginRequest)->isAccepted());
    }

    private function consumeEveryAttempt(?string $clientAddress): void
    {
        for ($attemptNumber = 1; $attemptNumber <= self::MAXIMUM_ATTEMPTS; ++$attemptNumber) {
            $this->administratorLoginRateLimiter->consume($this->createLoginRequest($clientAddress, 'admin'));
        }
    }

    private function createLoginRequest(?string $clientAddress, string $username): Request
    {
        $loginRequest = Request::create('/admin/login', 'POST', ['_username' => $username]);
        $loginRequest->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $username);
        if (null === $clientAddress) {
            $loginRequest->server->remove('REMOTE_ADDR');

            return $loginRequest;
        }

        $loginRequest->server->set('REMOTE_ADDR', $clientAddress);

        return $loginRequest;
    }

    private function createKeyRecordingLimiterFactory(): RateLimiterFactoryInterface
    {
        return new class ($this->limiterFactory, $this->createdLimiterKeys) implements RateLimiterFactoryInterface {
            /**
             * @param list<string|null> $createdLimiterKeys
             */
            public function __construct(
                private readonly RateLimiterFactoryInterface $limiterFactory,
                private array &$createdLimiterKeys,
            ) {
            }

            public function create(?string $key = null): LimiterInterface
            {
                $this->createdLimiterKeys[] = $key;

                return $this->limiterFactory->create($key);
            }
        };
    }
}
