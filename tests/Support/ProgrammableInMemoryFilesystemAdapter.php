<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Closure;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;

/**
 * Behaves like the SFTP adapter when asked to: a refused delete raises nothing, a failed listing lists nothing.
 */
final readonly class ProgrammableInMemoryFilesystemAdapter implements FilesystemAdapter
{
    /**
     * @param list<Closure(string): void> $writeListeners called with the path before each write
     * @param list<Closure(): void> $listingListeners called before each listing
     */
    public function __construct(
        private InMemoryFilesystemAdapter $storedFiles,
        private bool $refusesDeletes,
        private bool $truncatesWrites,
        private bool $listsNothing,
        private bool $rootDirectoryIsMissing,
        private array $writeListeners,
        private array $listingListeners,
    ) {
    }

    public function fileExists(string $path): bool
    {
        return $this->storedFiles->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        // The in-memory adapter has no directory of its own: the root exists unless a test removes it.
        if ('' === $path) {
            return !$this->rootDirectoryIsMissing;
        }

        return $this->storedFiles->directoryExists($path);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        foreach ($this->writeListeners as $writeListener) {
            $writeListener($path);
        }

        $writtenContents = $this->truncatesWrites ? substr($contents, 0, -1) : $contents;
        $this->storedFiles->write($path, $writtenContents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->storedFiles->writeStream($path, $contents, $config);
    }

    public function read(string $path): string
    {
        return $this->storedFiles->read($path);
    }

    public function readStream(string $path)
    {
        return $this->storedFiles->readStream($path);
    }

    public function delete(string $path): void
    {
        if ($this->refusesDeletes) {
            return;
        }

        $this->storedFiles->delete($path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->storedFiles->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->storedFiles->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->storedFiles->setVisibility($path, $visibility);
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->storedFiles->visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->storedFiles->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->storedFiles->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->storedFiles->fileSize($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        foreach ($this->listingListeners as $listingListener) {
            $listingListener();
        }

        if ($this->listsNothing) {
            return [];
        }

        return $this->storedFiles->listContents($path, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->storedFiles->move($source, $destination, $config);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->storedFiles->copy($source, $destination, $config);
    }
}
