<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Reads the mount table rather than comparing devices: the anonymous volume of the image puts /app/var and the data directory on the same device.
 */
final readonly class DataDirectoryMountCheck
{
    private const int MOUNT_POINT_FIELD_INDEX = 4;

    public function __construct(
        #[Autowire('/proc/self/mountinfo')]
        private string $mountInfoFilePath,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * Null when the directory or the mount table cannot be read.
     */
    public function isMountPoint(string $directoryPath): ?bool
    {
        $resolvedDirectoryPath = realpath($directoryPath);
        if (false === $resolvedDirectoryPath) {
            return null;
        }

        try {
            $mountInfoContents = $this->filesystem->readFile($this->mountInfoFilePath);
        } catch (IOException) {
            return null;
        }

        foreach (explode("\n", $mountInfoContents) as $mountInfoLine) {
            if ($resolvedDirectoryPath === $this->readMountPoint($mountInfoLine)) {
                return true;
            }
        }

        return false;
    }

    private function readMountPoint(string $mountInfoLine): ?string
    {
        $mountInfoFields = explode(' ', $mountInfoLine);
        $escapedMountPoint = $mountInfoFields[self::MOUNT_POINT_FIELD_INDEX] ?? null;
        if (null === $escapedMountPoint) {
            return null;
        }

        // The mount table writes a space in a path as "\040" and a backslash as "\134".
        return stripcslashes($escapedMountPoint);
    }
}
