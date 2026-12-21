<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * For WebTestCase classes: checks the last response of the client.
 */
trait AdministrationSecurityHeadersAssertionsTrait
{
    protected static function assertResponseHasAdministrationSecurityHeaders(KernelBrowser $client, string $expectedReferrerPolicy = 'same-origin'): void
    {
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('Content-Security-Policy', "frame-ancestors 'none'");
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('Referrer-Policy', $expectedReferrerPolicy);
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }
}
