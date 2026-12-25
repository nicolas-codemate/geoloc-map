<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The address of the setup page that the web container prints at start, built from the first address of SERVER_NAME.
 */
final readonly class AdministrationSetupAddress
{
    public const string PATH = '/admin/setup';

    public const string TOKEN_QUERY_PARAMETER = 'token';

    public const string HOST_PLACEHOLDER = 'YOUR-DOMAIN';

    // The address always starts with https: 443 is its default port, and 80 is the HTTP port, never the HTTPS one.
    private const array PORTS_LEFT_OUT = [80, 443];

    private function __construct(
        public string $url,
        public bool $usesHostPlaceholder,
    ) {
    }

    /**
     * For example "localhost, php:80" gives "https://localhost/admin/setup?token=...", "carte.example.com:8443" keeps its port,
     * and ":80" or "*.example.com", which name no host, give "https://YOUR-DOMAIN/admin/setup?token=...".
     */
    public static function build(string $serverName, string $token): self
    {
        $firstServerAddress = ServerAddress::parseFirstAddressOf($serverName);
        if (null === $firstServerAddress || $firstServerAddress->hasWildcardHost()) {
            return new self(self::formatUrl(self::HOST_PLACEHOLDER, $token), usesHostPlaceholder: true);
        }

        $hostAndPort = $firstServerAddress->host;
        $port = $firstServerAddress->port;
        if (null !== $port && !in_array($port, self::PORTS_LEFT_OUT, true)) {
            $hostAndPort .= ':' . $port;
        }

        return new self(self::formatUrl($hostAndPort, $token), usesHostPlaceholder: false);
    }

    private static function formatUrl(string $hostAndPort, string $token): string
    {
        return sprintf('https://%s%s?%s=%s', $hostAndPort, self::PATH, self::TOKEN_QUERY_PARAMETER, rawurlencode($token));
    }
}
