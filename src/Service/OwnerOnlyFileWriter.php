<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Restricts the permissions before writing, so the file is never readable by other users, even for a moment.
 */
final readonly class OwnerOnlyFileWriter
{
    private const int OWNER_ONLY_FILE_PERMISSIONS = 0o600;

    private const int TEMPORARY_FILE_RANDOM_BYTE_COUNT = 16;

    public function __construct(
        private Filesystem $filesystem,
    ) {
    }

    /**
     * Refuses a path that exists and is not a regular file before touching it, so the permissions of a directory or a device never change.
     *
     * @throws IOException whose message names the given path, never the temporary file the write goes through
     */
    public function write(string $filePath, string $contents): void
    {
        if (is_dir($filePath)) {
            throw new IOException(sprintf('%s is a directory: give the path of the file to write.', $filePath), path: $filePath);
        }

        if (file_exists($filePath) && !is_file($filePath)) {
            throw new IOException(sprintf('%s is not a regular file: give the path of the file to write.', $filePath), path: $filePath);
        }

        $this->filesystem->touch($filePath);
        $this->filesystem->chmod($filePath, self::OWNER_ONLY_FILE_PERMISSIONS);

        try {
            $this->filesystem->dumpFile($filePath, $contents);
        } catch (IOException $ioException) {
            throw new IOException(sprintf('Cannot write the file %s.', $filePath), previous: $ioException, path: $filePath);
        }
    }

    /**
     * The final name only appears once the file is complete, so a reader never sees a half-written file.
     * The temporary file sits in the same directory, so the rename never crosses a file system, and is removed when the write or the rename fails.
     * Without overwrite, any existing name is refused, even a file this process cannot read or a link to nothing:
     * the rename of Filesystem only refuses a target it can read.
     *
     * @throws Throwable
     */
    public function writeThroughTemporaryFile(string $filePath, string $temporaryFilePrefix, string $contents, bool $overwrite): void
    {
        if (!$overwrite && (file_exists($filePath) || is_link($filePath))) {
            throw new IOException(sprintf('%s already exists: it is never replaced.', $filePath), path: $filePath);
        }

        $temporaryFilePath = dirname($filePath) . '/' . $temporaryFilePrefix . bin2hex(random_bytes(self::TEMPORARY_FILE_RANDOM_BYTE_COUNT));

        try {
            $this->write($temporaryFilePath, $contents);
            $this->filesystem->rename($temporaryFilePath, $filePath, $overwrite);
        } catch (Throwable $exception) {
            $this->filesystem->remove($temporaryFilePath);

            throw $exception;
        }
    }

    /**
     * True for the exact name writeThroughTemporaryFile() gives its temporary files: the prefix then 32 lowercase hexadecimal characters.
     */
    public function isTemporaryFileName(string $fileName, string $temporaryFilePrefix): bool
    {
        $randomPartPattern = sprintf('/\A%s[0-9a-f]{%d}\z/', preg_quote($temporaryFilePrefix, '/'), self::TEMPORARY_FILE_RANDOM_BYTE_COUNT * 2);

        return 1 === preg_match($randomPartPattern, $fileName);
    }
}
