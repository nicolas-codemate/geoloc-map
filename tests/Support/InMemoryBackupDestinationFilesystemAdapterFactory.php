<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\BackupDestination;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use Closure;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Throwable;

/**
 * Replaces every backup destination with files kept in memory, one set per BackupDestination::describe(), shared by every adapter it creates.
 */
final class InMemoryBackupDestinationFilesystemAdapterFactory implements BackupDestinationFilesystemAdapterFactoryInterface
{
    /** @var array<string, InMemoryFilesystemAdapter> */
    private array $storedFilesByDescribedDestination = [];

    /** @var array<string, Throwable> */
    private array $connectionFailuresByDescribedDestination = [];

    /** @var array<string, true> */
    private array $describedDestinationsRefusingDeletes = [];

    /** @var array<string, true> */
    private array $describedDestinationsTruncatingWrites = [];

    /** @var array<string, true> */
    private array $describedDestinationsListingNothing = [];

    /** @var array<string, true> */
    private array $describedDestinationsWithoutRootDirectory = [];

    /** @var array<string, list<Closure(string): void>> */
    private array $writeListenersByDescribedDestination = [];

    /** @var array<string, list<Closure(): void>> */
    private array $listingListenersByDescribedDestination = [];

    /** @var array<string, int> */
    private array $adapterCreationCountsByDescribedDestination = [];

    public function createFilesystemAdapter(BackupDestination $backupDestination): FilesystemAdapter
    {
        $describedDestination = $backupDestination->describe();
        $this->adapterCreationCountsByDescribedDestination[$describedDestination] = $this->countAdapterCreations($describedDestination) + 1;

        if (array_key_exists($describedDestination, $this->connectionFailuresByDescribedDestination)) {
            throw $this->connectionFailuresByDescribedDestination[$describedDestination];
        }

        return new ProgrammableInMemoryFilesystemAdapter(
            $this->getAdapter($describedDestination),
            array_key_exists($describedDestination, $this->describedDestinationsRefusingDeletes),
            array_key_exists($describedDestination, $this->describedDestinationsTruncatingWrites),
            array_key_exists($describedDestination, $this->describedDestinationsListingNothing),
            array_key_exists($describedDestination, $this->describedDestinationsWithoutRootDirectory),
            $this->writeListenersByDescribedDestination[$describedDestination] ?? [],
            $this->listingListenersByDescribedDestination[$describedDestination] ?? [],
        );
    }

    /**
     * The files of the destination, read and written without any programmed misbehaviour.
     */
    public function getAdapter(string $describedDestination): InMemoryFilesystemAdapter
    {
        return $this->storedFilesByDescribedDestination[$describedDestination] ??= new InMemoryFilesystemAdapter();
    }

    /**
     * Counts the failed creations too.
     */
    public function countAdapterCreations(string $describedDestination): int
    {
        return $this->adapterCreationCountsByDescribedDestination[$describedDestination] ?? 0;
    }

    /**
     * @return list<string> the files at the root of the destination, sorted by name
     */
    public function listStoredFileNames(string $describedDestination): array
    {
        $storedFileNames = [];
        foreach ($this->getAdapter($describedDestination)->listContents('', false) as $storageAttributes) {
            if ($storageAttributes instanceof FileAttributes) {
                $storedFileNames[] = $storageAttributes->path();
            }
        }
        sort($storedFileNames);

        return $storedFileNames;
    }

    public function failConnectionsTo(string $describedDestination, Throwable $connectionFailure): void
    {
        $this->connectionFailuresByDescribedDestination[$describedDestination] = $connectionFailure;
    }

    public function stopFailing(string $describedDestination): void
    {
        unset($this->connectionFailuresByDescribedDestination[$describedDestination]);
    }

    public function refuseDeletes(string $describedDestination): void
    {
        $this->describedDestinationsRefusingDeletes[$describedDestination] = true;
    }

    /**
     * Each write stores one byte less than it was given.
     */
    public function truncateWrites(string $describedDestination): void
    {
        $this->describedDestinationsTruncatingWrites[$describedDestination] = true;
    }

    public function listNothing(string $describedDestination): void
    {
        $this->describedDestinationsListingNothing[$describedDestination] = true;
    }

    public function removeRootDirectory(string $describedDestination): void
    {
        $this->describedDestinationsWithoutRootDirectory[$describedDestination] = true;
    }

    /**
     * @param Closure(string): void $writeListener called with the path before each write
     */
    public function runBeforeEachWrite(string $describedDestination, Closure $writeListener): void
    {
        $this->writeListenersByDescribedDestination[$describedDestination][] = $writeListener;
    }

    public function advanceClockOnEachWrite(string $describedDestination, MockClock $clock, int $seconds): void
    {
        $this->runBeforeEachWrite($describedDestination, static function () use ($clock, $seconds): void {
            $clock->sleep($seconds);
        });
    }

    public function advanceClockOnEachListing(string $describedDestination, MockClock $clock, int $seconds): void
    {
        $this->listingListenersByDescribedDestination[$describedDestination][] = static function () use ($clock, $seconds): void {
            $clock->sleep($seconds);
        };
    }
}
