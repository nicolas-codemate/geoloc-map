<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The name that tells, in a backup e-mail, which geoloc-map instance sent it: the first host of SERVER_NAME, the host name of the server otherwise.
 */
final readonly class BackupEmailInstanceName
{
    private const string FALLBACK_INSTANCE_NAME = 'geoloc-map';

    // An optional scheme, then a host name (a wildcard is accepted) or an IPv6 address between brackets, then an optional port and path.
    private const string FIRST_SERVER_ADDRESS_PATTERN = '~^(?:[a-z][a-z0-9+.-]*://)?(?<host>\[[0-9a-f:.]+\]|[a-z0-9._*-]+)(?::\d+)?(?:/.*)?$~i';

    public function __construct(
        #[Autowire(env: 'SERVER_NAME')]
        private string $serverName,
    ) {
    }

    /**
     * For example "https://carte.example.fr" and "carte.example.fr:443, php:80" give "carte.example.fr".
     */
    public function resolve(): string
    {
        $serverAddresses = preg_split('/[\s,]+/', $this->serverName, -1, PREG_SPLIT_NO_EMPTY);
        $firstServerAddress = false === $serverAddresses ? '' : ($serverAddresses[0] ?? '');

        if (1 === preg_match(self::FIRST_SERVER_ADDRESS_PATTERN, $firstServerAddress, $matches)) {
            return $matches['host'];
        }

        $serverHostName = gethostname();

        return false === $serverHostName || '' === $serverHostName ? self::FALLBACK_INSTANCE_NAME : $serverHostName;
    }
}
