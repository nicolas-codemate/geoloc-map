<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Fails to read the files a test names, as the real filesystem does for a file the process has no right to read, and counts the reads of each file.
 */
final class FilesystemWithUnreadableFiles extends Filesystem
{
    /** @var array<string, true> */
    private array $unreadableFilePaths = [];

    /** @var array<string, true> */
    private array $filePathsDeletedWhenRead = [];

    /** @var array<string, int> */
    private array $readCountsByFilePath = [];

    public function makeUnreadable(string $filePath): void
    {
        $this->unreadableFilePaths[$filePath] = true;
    }

    /**
     * As when another process deletes the file between its listing and its reading.
     */
    public function deleteWhenRead(string $filePath): void
    {
        $this->filePathsDeletedWhenRead[$filePath] = true;
    }

    /**
     * @return array<string, int> keyed by file path
     */
    public function listReadCountsByFilePath(): array
    {
        return $this->readCountsByFilePath;
    }

    public function readFile(string $filename): string
    {
        $this->readCountsByFilePath[$filename] = ($this->readCountsByFilePath[$filename] ?? 0) + 1;

        if (array_key_exists($filename, $this->unreadableFilePaths)) {
            throw new IOException(sprintf('Failed to read file "%s": Permission denied.', $filename), 0, null, $filename);
        }

        if (array_key_exists($filename, $this->filePathsDeletedWhenRead)) {
            unlink($filename);
        }

        return parent::readFile($filename);
    }
}
