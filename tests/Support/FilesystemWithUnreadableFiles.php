<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Fails to read the files a test names, as the real filesystem does for a file the process has no right to read.
 */
final class FilesystemWithUnreadableFiles extends Filesystem
{
    /** @var array<string, true> */
    private array $unreadableFilePaths = [];

    public function makeUnreadable(string $filePath): void
    {
        $this->unreadableFilePaths[$filePath] = true;
    }

    public function readFile(string $filename): string
    {
        if (array_key_exists($filename, $this->unreadableFilePaths)) {
            throw new IOException(sprintf('Failed to read file "%s": Permission denied.', $filename), 0, null, $filename);
        }

        return parent::readFile($filename);
    }
}
