<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * WebTestCase::createClient() replaces the client server parameters with its own, so the HTTPS default is added here.
 * A test that needs plain HTTP requests an absolute "http://" URI.
 */
final class HttpsByDefaultKernelBrowser extends KernelBrowser
{
    /**
     * @param array<string, mixed> $server
     */
    public function setServerParameters(array $server): void
    {
        parent::setServerParameters(['HTTPS' => 'on', ...$server]);
    }
}
