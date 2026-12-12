<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\UnreadableEncryptedFileException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\KeyManagement\SelfContainedFormat;
use Symfony\Component\KeyManagement\StoredFormat;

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
     * Tells an encrypted file that cannot be decrypted from a plain one: every encrypted file starts with the id of its envelope format.
     */
    public function looksEncrypted(string $contents): bool
    {
        if ('' === $contents) {
            return false;
        }

        return in_array(ord($contents[0]), [SelfContainedFormat::ID, StoredFormat::ID], true);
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
}
