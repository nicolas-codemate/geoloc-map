<?php

declare(strict_types=1);

namespace App\Service;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Reads and writes a small JSON state file of GEOLOC_DATA_DIR that the scheduler container writes and the web container reads.
 */
final readonly class DataDirectoryJsonFile
{
    public const string STORED_DATE_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private Filesystem $filesystem,
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
    ) {
    }

    /**
     * Returns null when the file is missing, unreadable, not JSON, or not a JSON array or object.
     *
     * @return array<mixed>|null
     */
    public function read(string $filePath): ?array
    {
        try {
            $fileContents = $this->filesystem->readFile($filePath);
        } catch (IOException) {
            return null;
        }

        try {
            $storedValues = json_decode($fileContents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($storedValues)) {
            return null;
        }

        return $storedValues;
    }

    /**
     * Replaces the whole file.
     *
     * @param array<mixed> $values
     * @param int          $jsonFlags JSON_THROW_ON_ERROR is always added
     *
     * @throws IOException
     */
    public function write(string $filePath, string $temporaryFilePrefix, array $values, int $jsonFlags = 0): void
    {
        $fileContents = json_encode($values, $jsonFlags | JSON_THROW_ON_ERROR);
        $temporaryFilePath = dirname($filePath) . '/' . $temporaryFilePrefix . bin2hex(random_bytes(16));

        $this->ownerOnlyFileWriter->writeThroughTemporaryFile($temporaryFilePath, $filePath, $fileContents, overwrite: true);
    }

    public static function formatStoredDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::STORED_DATE_FORMAT);
    }

    public static function parseStoredDate(mixed $storedDate): ?DateTimeImmutable
    {
        if (!is_string($storedDate)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(self::STORED_DATE_FORMAT, $storedDate, new DateTimeZone('UTC'));
        // A date that does not exist, such as month 13, is shifted by createFromFormat(): formatting it back tells.
        if (false === $date || $date->format(self::STORED_DATE_FORMAT) !== $storedDate) {
            return null;
        }

        return $date;
    }
}
