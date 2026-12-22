<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\PendingConfigurationImportStore;

/**
 * For a test case using TemporarySqliteDatabaseTrait.
 */
trait PendingConfigurationFileTrait
{
    /**
     * @return list<string>
     */
    private function findPendingFilePaths(): array
    {
        return glob($this->getTemporarySqliteDirectory() . '/pending-imports/*') ?: [];
    }

    private function readPendingImportFileContents(string $plainContents): string
    {
        $pendingImportStore = static::getContainer()->get(PendingConfigurationImportStore::class);
        $this->assertInstanceOf(PendingConfigurationImportStore::class, $pendingImportStore);
        $pendingImportId = $pendingImportStore->save($plainContents);

        return (string) file_get_contents($this->getTemporarySqliteDirectory() . '/pending-imports/' . $pendingImportId . '.json.enc');
    }

    private function replaceThePendingFileContentsWith(string $plainContents): void
    {
        $pendingFilePaths = $this->findPendingFilePaths();
        $this->assertCount(1, $pendingFilePaths);

        $encryptedContents = $this->readPendingImportFileContents($plainContents);
        foreach (array_diff($this->findPendingFilePaths(), $pendingFilePaths) as $temporaryFilePath) {
            unlink($temporaryFilePath);
        }
        file_put_contents($pendingFilePaths[0], $encryptedContents);
    }
}
