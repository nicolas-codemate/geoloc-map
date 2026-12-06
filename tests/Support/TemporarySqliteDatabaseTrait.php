<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Points GEOLOC_DATA_DIR to a fresh directory for one test. Call it before booting the kernel.
 */
trait TemporarySqliteDatabaseTrait
{
    private const array OVERRIDDEN_ENVIRONMENT_VARIABLES = ['GEOLOC_DATA_DIR', 'GEOLOC_CONFIG_SOURCE', 'GEOLOC_SCHEMA_MIGRATION', 'GEOLOC_OBJECTS'];

    private ?string $temporarySqliteDirectory = null;

    /** @var array<string, array{env: mixed, server: mixed, process: string|false}> */
    private array $environmentValuesBeforeTemporaryDatabase = [];

    protected function useTemporarySqliteDatabase(string $configurationSource = 'json'): string
    {
        $temporarySqliteDirectory = sys_get_temp_dir() . '/geoloc_map_test_' . uniqid();
        mkdir($temporarySqliteDirectory);
        $this->temporarySqliteDirectory = $temporarySqliteDirectory;

        foreach (self::OVERRIDDEN_ENVIRONMENT_VARIABLES as $variableName) {
            $this->environmentValuesBeforeTemporaryDatabase[$variableName] = [
                'env' => $_ENV[$variableName] ?? null,
                'server' => $_SERVER[$variableName] ?? null,
                'process' => getenv($variableName),
            ];
        }

        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $temporarySqliteDirectory);
        $this->setTestEnvironmentVariable('GEOLOC_CONFIG_SOURCE', $configurationSource);

        return $temporarySqliteDirectory;
    }

    /**
     * Takes effect on the next kernel boot.
     */
    protected function setSchemaMigrationFlag(bool $schemaMigrationRunning): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_SCHEMA_MIGRATION', $schemaMigrationRunning ? '1' : '0');
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceGeolocObjectsEnvironmentValue(string $geolocObjectsValue): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_OBJECTS', $geolocObjectsValue);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function removeGeolocObjectsEnvironmentValue(): void
    {
        unset($_ENV['GEOLOC_OBJECTS'], $_SERVER['GEOLOC_OBJECTS']);
        putenv('GEOLOC_OBJECTS');
    }

    protected function createDatabaseSchema(KernelInterface $kernel): void
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        $migrationOutput = new BufferedOutput();
        $exitCode = $application->run(
            new ArrayInput(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]),
            $migrationOutput,
        );

        $this->assertSame(0, $exitCode, $migrationOutput->fetch());
    }

    protected function removeTemporarySqliteDatabase(): void
    {
        foreach ($this->environmentValuesBeforeTemporaryDatabase as $variableName => $previousValues) {
            $this->restoreEnvironmentValue($_ENV, $variableName, $previousValues['env']);
            $this->restoreEnvironmentValue($_SERVER, $variableName, $previousValues['server']);
            putenv(false === $previousValues['process'] ? $variableName : $variableName . '=' . $previousValues['process']);
        }
        $this->environmentValuesBeforeTemporaryDatabase = [];

        if (null === $this->temporarySqliteDirectory) {
            return;
        }

        $this->removeDirectoryWithItsFiles($this->temporarySqliteDirectory);
        $this->temporarySqliteDirectory = null;
    }

    private function setTestEnvironmentVariable(string $variableName, string $value): void
    {
        $_ENV[$variableName] = $value;
        $_SERVER[$variableName] = $value;
    }

    /**
     * @param array<string, mixed> $environment
     */
    private function restoreEnvironmentValue(array &$environment, string $variableName, mixed $previousValue): void
    {
        if (null === $previousValue) {
            unset($environment[$variableName]);

            return;
        }

        $environment[$variableName] = $previousValue;
    }

    private function removeDirectoryWithItsFiles(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $fileNames = array_diff(scandir($directory) ?: [], ['.', '..']);
        foreach ($fileNames as $fileName) {
            unlink($directory . '/' . $fileName);
        }
        rmdir($directory);
    }
}
