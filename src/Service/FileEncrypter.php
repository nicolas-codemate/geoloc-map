<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\UnreadableEncryptedFileException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\Envelope;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

/**
 * Encrypts a whole file with GEOLOC_ENCRYPTION_KEY. The whole file is held in memory: the SQLite base is small.
 */
final readonly class FileEncrypter
{
    private const string KEY_IDENTIFIER = 'geoloc_master';

    // Differs from the data authenticated with a column value, so a stored value cannot pass as a file.
    private const string ADDITIONAL_AUTHENTICATED_DATA = 'geoloc-map/encrypted-file/v1';

    public function __construct(
        private EnvelopeEncrypterInterface $envelopeEncrypter,
        private EnvelopeDecrypterInterface $envelopeDecrypter,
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
        $envelope = $this->envelopeEncrypter->encrypt(self::KEY_IDENTIFIER, $plainContents, self::ADDITIONAL_AUTHENTICATED_DATA);

        return (string) $envelope;
    }

    /**
     * @throws KeyManagementExceptionInterface
     */
    public function decryptContents(string $encryptedContents): string
    {
        $envelope = Envelope::fromBytes($encryptedContents);

        return $this->envelopeDecrypter->decrypt($envelope, self::ADDITIONAL_AUTHENTICATED_DATA);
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
