<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\ConfigurationBackupStore;
use App\Service\ContentEncrypter;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use Closure;
use LogicException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\Envelope;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;

final class ConfigurationBackupStoreBuilder
{
    public static function build(
        FileEncrypter $fileEncrypter,
        GeolocDataDirectory $geolocDataDirectory,
        ClockInterface $clock,
        Filesystem $backupFilesystem = new Filesystem(),
    ): ConfigurationBackupStore {
        return self::buildWithDataDirectoryProvider(
            $fileEncrypter,
            static fn (): GeolocDataDirectory => $geolocDataDirectory,
            $clock,
            $backupFilesystem,
        );
    }

    /**
     * For an object that needs a store in its constructor and never reads it in the test.
     */
    public static function buildUnused(): ConfigurationBackupStore
    {
        $unusedEnvelopeEncrypter = new class implements EnvelopeEncrypterInterface, EnvelopeDecrypterInterface {
            public function encrypt(string $key, string $plaintext, string $aad = ''): Envelope
            {
                throw new LogicException('This backup store never encrypts.');
            }

            public function decrypt(Envelope $envelope, string $aad = ''): string
            {
                throw new LogicException('This backup store never decrypts.');
            }
        };

        return self::buildWithDataDirectoryProvider(
            new FileEncrypter(new ContentEncrypter($unusedEnvelopeEncrypter, $unusedEnvelopeEncrypter), new Filesystem()),
            static fn (): GeolocDataDirectory => throw new LogicException('This backup store never reads the data directory.'),
            new MockClock(),
            new Filesystem(),
        );
    }

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    private static function buildWithDataDirectoryProvider(
        FileEncrypter $fileEncrypter,
        Closure $geolocDataDirectoryProvider,
        ClockInterface $clock,
        Filesystem $backupFilesystem,
    ): ConfigurationBackupStore {
        return new ConfigurationBackupStore(
            $fileEncrypter,
            $backupFilesystem,
            new OwnerOnlyFileWriter(new Filesystem()),
            $clock,
            $geolocDataDirectoryProvider,
        );
    }
}
