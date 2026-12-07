<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\UnreadableEncryptedFileException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

/**
 * Encrypts a whole file with GEOLOC_ENCRYPTION_KEY. The whole file is held in memory: the SQLite base is small.
 */
final readonly class FileEncrypter
{
    // Differs from the data authenticated with a column value, so a stored value cannot pass as a file.
    private const string ADDITIONAL_AUTHENTICATED_DATA = 'geoloc-map/encrypted-file/v1';

    public function __construct(
        private ContentEncrypter $contentEncrypter,
        private Filesystem $filesystem,
    ) {
    }

    public function encryptFile(string $plainFilePath, string $encryptedFilePath): void
    {
        $plainContents = $this->filesystem->readFile($plainFilePath);

        $this->filesystem->dumpFile($encryptedFilePath, $this->encryptContents($plainContents));
    }

    public function encryptContents(string $plainContents): string
    {
        return $this->contentEncrypter->encrypt($plainContents, self::ADDITIONAL_AUTHENTICATED_DATA);
    }

    /**
     * @throws KeyManagementExceptionInterface
     */
    public function decryptContents(string $encryptedContents): string
    {
        return $this->contentEncrypter->decrypt($encryptedContents, self::ADDITIONAL_AUTHENTICATED_DATA);
    }

    /**
     * @throws UnreadableEncryptedFileException
     */
    public function decryptFileContents(string $encryptedFilePath): string
    {
        try {
            $encryptedContents = $this->filesystem->readFile($encryptedFilePath);
        } catch (IOException $exception) {
            throw UnreadableEncryptedFileException::cannotBeRead($encryptedFilePath, $exception);
        }

        try {
            return $this->decryptContents($encryptedContents);
        } catch (KeyManagementExceptionInterface $exception) {
            throw UnreadableEncryptedFileException::cannotBeDecrypted($encryptedFilePath, $exception);
        }
    }

    /**
     * Writes nothing when the file cannot be decrypted.
     *
     * @throws UnreadableEncryptedFileException
     */
    public function decryptFile(string $encryptedFilePath, string $decryptedFilePath): void
    {
        $decryptedContents = $this->decryptFileContents($encryptedFilePath);

        $this->filesystem->dumpFile($decryptedFilePath, $decryptedContents);
    }
}
