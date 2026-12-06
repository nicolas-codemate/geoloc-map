<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Points GEOLOC_DATA_DIR to a fresh directory for one test. Call it before booting the kernel.
 */
trait TemporarySqliteDatabaseTrait
{
    private const array OVERRIDDEN_ENVIRONMENT_VARIABLES = ['GEOLOC_DATA_DIR', 'GEOLOC_CONFIG_SOURCE'];

    private ?string $temporarySqliteDirectory = null;

    /** @var array<string, array{env: mixed, server: mixed}> */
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
            ];
        }

        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $temporarySqliteDirectory);
        $this->setTestEnvironmentVariable('GEOLOC_CONFIG_SOURCE', $configurationSource);

        return $temporarySqliteDirectory;
    }

    protected function removeTemporarySqliteDatabase(): void
    {
        foreach ($this->environmentValuesBeforeTemporaryDatabase as $variableName => $previousValues) {
            $this->restoreEnvironmentValue($_ENV, $variableName, $previousValues['env']);
            $this->restoreEnvironmentValue($_SERVER, $variableName, $previousValues['server']);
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
