<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\ServerAddress;

/**
 * The name that tells, in a backup e-mail, which geoloc-map instance sent it: the first host of SERVER_NAME, the host name of the server otherwise.
 */
final readonly class BackupEmailInstanceName
{
    private const string FALLBACK_INSTANCE_NAME = 'geoloc-map';

    public function __construct(
        private string $serverName,
    ) {
    }

    /**
     * Reads the process environment: in the FrankenPHP worker, $_SERVER['SERVER_NAME'] (hence env(SERVER_NAME)) holds the host of the current request.
     */
    public static function fromProcessEnvironment(): self
    {
        $serverName = getenv('SERVER_NAME');

        return new self(false === $serverName ? '' : $serverName);
    }

    /**
     * For example "https://carte.example.fr" and "carte.example.fr:443, php:80" give "carte.example.fr".
     */
    public function resolve(): string
    {
        $firstServerAddress = ServerAddress::parseFirstAddressOf($this->serverName);
        if (null !== $firstServerAddress) {
            return $firstServerAddress->host;
        }

        $serverHostName = gethostname();

        return false === $serverHostName || '' === $serverHostName ? self::FALLBACK_INSTANCE_NAME : $serverHostName;
    }
}
