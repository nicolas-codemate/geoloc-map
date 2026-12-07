<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Closure;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * For WebTestCase classes that also use TemporarySqliteDatabaseTrait: builds a database with maps and a logged-in administrator client.
 */
trait LoggedInAdministrationClientTrait
{
    private string $administrationPasswordHash = '';

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     * @param (Closure(): void)|null $replaceEnvironmentValuesBeforeKernelBoot
     */
    protected function prepareAdministrationDatabaseWithMaps(array $pivotMapConfigurations, ?Closure $replaceEnvironmentValuesBeforeKernelBoot = null): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->administrationPasswordHash = self::hashAdminPassword();
        $this->replaceAdminPasswordHashEnvironmentValue($this->administrationPasswordHash);
        if (null !== $replaceEnvironmentValuesBeforeKernelBoot) {
            $replaceEnvironmentValuesBeforeKernelBoot();
        }
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations($pivotMapConfigurations);
        self::ensureKernelShutdown();
    }

    protected function createLoggedInAdministrationClient(bool $keepKernelBetweenRequests = false): KernelBrowser
    {
        $client = static::createClient();
        if ($keepKernelBetweenRequests) {
            $client->disableReboot();
        }
        $client->loginUser(new InMemoryUser('admin', $this->administrationPasswordHash, ['ROLE_ADMIN']), 'admin');

        return $client;
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     * @param (Closure(): void)|null $replaceEnvironmentValuesBeforeKernelBoot
     */
    protected function createLoggedInAdministrationClientWithMaps(array $pivotMapConfigurations, ?Closure $replaceEnvironmentValuesBeforeKernelBoot = null, bool $keepKernelBetweenRequests = false): KernelBrowser
    {
        $this->prepareAdministrationDatabaseWithMaps($pivotMapConfigurations, $replaceEnvironmentValuesBeforeKernelBoot);

        return $this->createLoggedInAdministrationClient($keepKernelBetweenRequests);
    }
}
