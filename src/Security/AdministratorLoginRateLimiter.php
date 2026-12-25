<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One limit per client address, whatever the username sent: with a single account, a limit per username
 * only lets a client store one more limit for each username it invents.
 *
 * Not peekable on purpose: the firewall would then also count the requests refused before this limiter runs,
 * such as a request refused for its CSRF token.
 */
final readonly class AdministratorLoginRateLimiter implements RequestRateLimiterInterface
{
    private const string LIMIT_OF_REQUESTS_WITHOUT_ADDRESS = 'unknown address';

    /**
     * An IPv6 client commonly gets a whole /64 network: its 8 last bytes are not part of the limit.
     */
    private const int IPV6_BYTES_CHOSEN_BY_THE_CLIENT = 8;

    public function __construct(
        #[Target('administrator_login.limiter')]
        private RateLimiterFactoryInterface $administratorLoginLimiter,
    ) {
    }

    public function consume(Request $request): RateLimit
    {
        return $this->createClientAddressLimiter($request)->consume();
    }

    public function reset(Request $request): void
    {
        $this->createClientAddressLimiter($request)->reset();
    }

    private function createClientAddressLimiter(Request $request): LimiterInterface
    {
        $clientAddress = $request->getClientIp();
        if (null === $clientAddress) {
            return $this->administratorLoginLimiter->create(self::LIMIT_OF_REQUESTS_WITHOUT_ADDRESS);
        }

        $clientNetwork = IpUtils::anonymize($clientAddress, 0, self::IPV6_BYTES_CHOSEN_BY_THE_CLIENT);

        return $this->administratorLoginLimiter->create($clientNetwork);
    }
}
