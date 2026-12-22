<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * For WebTestCase classes. Each login costs an attempt, so the attempts are cleared after each test.
 */
trait LoginFormTrait
{
    use RateLimiterCleanupTrait;

    private function submitLoginForm(KernelBrowser $client, string $password): void
    {
        $client->request('GET', '/admin/login');
        $client->submitForm('Se connecter', ['_password' => $password]);
    }
}
