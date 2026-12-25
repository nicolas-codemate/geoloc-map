<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The first address of SERVER_NAME, the value Caddy reads to know which host names the site answers to.
 */
final readonly class ServerAddress
{
    // An optional scheme, then a host name (a wildcard is accepted) or an IPv6 address between brackets, then an optional port and path.
    private const string FIRST_SERVER_ADDRESS_PATTERN = '~^(?:[a-z][a-z0-9+.-]*://)?(?<host>\[[0-9a-f:.]+\]|[a-z0-9._*-]+)(?::(?<port>\d+))?(?:/.*)?$~i';

    private function __construct(
        public string $host,
        public ?int $port,
    ) {
    }

    /**
     * Reads the process environment: in the FrankenPHP worker, $_SERVER['SERVER_NAME'] (hence env(SERVER_NAME)) holds the host of the current request.
     * Returns an empty string when SERVER_NAME is not set.
     */
    public static function readServerNameOfTheProcess(): string
    {
        $serverName = getenv('SERVER_NAME');

        return false === $serverName ? '' : $serverName;
    }

    /**
     * For example "https://carte.example.fr" and "carte.example.fr:443, php:80" give the host "carte.example.fr".
     * Returns null when the first address has no host, such as ":80" or "http://".
     */
    public static function parseFirstAddressOf(string $serverName): ?self
    {
        $serverAddresses = preg_split('/[\s,]+/', $serverName, -1, PREG_SPLIT_NO_EMPTY);
        $firstServerAddress = false === $serverAddresses ? '' : ($serverAddresses[0] ?? '');

        if (1 !== preg_match(self::FIRST_SERVER_ADDRESS_PATTERN, $firstServerAddress, $matches, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        $port = null === $matches['port'] ? null : (int) $matches['port'];

        return new self((string) $matches['host'], $port);
    }

    public function hasWildcardHost(): bool
    {
        return str_contains($this->host, '*');
    }
}
