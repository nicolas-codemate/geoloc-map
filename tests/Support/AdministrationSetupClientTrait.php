<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * For WebTestCase classes that use TemporarySqliteDatabaseTrait.
 */
trait AdministrationSetupClientTrait
{
    use AdministrationSetupTestTrait;

    private function createNotConfiguredClient(): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue('');
        $this->removeEncryptionKeyEnvironmentValue();
        $client = static::createClient();
        // The kernel keeps its services between requests, like a worker, so the log handlers of a test see every request.
        $client->disableReboot();
        $this->createDatabaseSchema($client->getKernel());
        $this->listenToAdministrationLogs();

        return $client;
    }
}
