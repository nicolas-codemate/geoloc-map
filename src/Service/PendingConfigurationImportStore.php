<?php

declare(strict_types=1);

namespace App\Service;

use Closure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

/**
 * Keeps an uploaded configuration file, encrypted, between its preview and its confirmation.
 */
final readonly class PendingConfigurationImportStore
{
    public const int MAXIMUM_AGE_IN_SECONDS = 3600;

    // Differs from the data authenticated by FileEncrypter, so a pending import cannot pass as a backup.
    private const string ADDITIONAL_AUTHENTICATED_DATA = 'geoloc-map/pending-configuration-import/v1';

    private const string PENDING_IMPORTS_DIRECTORY_NAME = 'pending-imports';

    private const string PENDING_IMPORT_FILE_EXTENSION = '.json.enc';

    private const string PENDING_IMPORT_ID_PATTERN = '/^[a-f0-9]{32}\z/';

    private const int PENDING_IMPORTS_DIRECTORY_PERMISSIONS = 0o700;

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private ContentEncrypter $contentEncrypter,
        private Filesystem $filesystem,
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
        private ClockInterface $clock,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    /**
     * @return string the id to give back to read() and delete()
     */
    public function save(string $fileContents): string
    {
        $this->deleteExpiredPendingImports();

        $this->filesystem->mkdir($this->getPendingImportsDirectoryPath(), self::PENDING_IMPORTS_DIRECTORY_PERMISSIONS);

        $pendingImportId = bin2hex(random_bytes(16));
        $pendingImportFilePath = $this->getPendingImportFilePath($pendingImportId);
        $encryptedContents = $this->contentEncrypter->encrypt($fileContents, self::ADDITIONAL_AUTHENTICATED_DATA);

        $this->ownerOnlyFileWriter->write($pendingImportFilePath, $encryptedContents);

        return $pendingImportId;
    }

    /**
     * Returns null when the pending import is unknown, expired (then deleted) or cannot be decrypted.
     */
    public function read(string $pendingImportId): ?string
    {
        if (!$this->isWellFormedPendingImportId($pendingImportId)) {
            return null;
        }

        $pendingImportFilePath = $this->getPendingImportFilePath($pendingImportId);
        if (!is_file($pendingImportFilePath)) {
            return null;
        }

        if ($this->isExpired($pendingImportFilePath)) {
            $this->filesystem->remove($pendingImportFilePath);

            return null;
        }

        try {
            $encryptedContents = $this->filesystem->readFile($pendingImportFilePath);
        } catch (IOException) {
            return null;
        }

        try {
            return $this->contentEncrypter->decrypt($encryptedContents, self::ADDITIONAL_AUTHENTICATED_DATA);
        } catch (KeyManagementExceptionInterface) {
            return null;
        }
    }

    public function delete(string $pendingImportId): void
    {
        if (!$this->isWellFormedPendingImportId($pendingImportId)) {
            return;
        }

        $this->filesystem->remove($this->getPendingImportFilePath($pendingImportId));
    }

    private function deleteExpiredPendingImports(): void
    {
        $pendingImportFilePaths = glob($this->getPendingImportsDirectoryPath() . '/*' . self::PENDING_IMPORT_FILE_EXTENSION);
        if (false === $pendingImportFilePaths) {
            return;
        }

        foreach ($pendingImportFilePaths as $pendingImportFilePath) {
            if ($this->isExpired($pendingImportFilePath)) {
                $this->filesystem->remove($pendingImportFilePath);
            }
        }
    }

    private function isExpired(string $pendingImportFilePath): bool
    {
        clearstatcache(true, $pendingImportFilePath);
        $lastModificationTimestamp = filemtime($pendingImportFilePath);
        if (false === $lastModificationTimestamp) {
            return true;
        }

        return $this->clock->now()->getTimestamp() - $lastModificationTimestamp > self::MAXIMUM_AGE_IN_SECONDS;
    }

    private function isWellFormedPendingImportId(string $pendingImportId): bool
    {
        return 1 === preg_match(self::PENDING_IMPORT_ID_PATTERN, $pendingImportId);
    }

    private function getPendingImportFilePath(string $pendingImportId): string
    {
        return $this->getPendingImportsDirectoryPath() . '/' . $pendingImportId . self::PENDING_IMPORT_FILE_EXTENSION;
    }

    private function getPendingImportsDirectoryPath(): string
    {
        $geolocDataDirectory = ($this->geolocDataDirectoryProvider)();

        return $geolocDataDirectory->path . '/' . self::PENDING_IMPORTS_DIRECTORY_NAME;
    }
}
