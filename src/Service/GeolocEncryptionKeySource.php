<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationStorageMode;
use App\Enum\EncryptionKeyOrigin;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\GeolocEncryptionKey;
use Closure;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A non-blank GEOLOC_ENCRYPTION_KEY wins. In database mode only, the key file of the data directory comes next.
 * The file is read at each call, so a key written while the workers run is found without a restart.
 */
final readonly class GeolocEncryptionKeySource
{
    public const string KEY_FILE_NAME = 'encryption.key';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_ENCRYPTION_KEY')]
        #[SensitiveParameter]
        private string $environmentEncodedKey,
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * @throws InvalidEncryptionKeyException when the key file exists but cannot be read
     */
    public function find(): ?GeolocEncryptionKey
    {
        if ('' !== trim($this->environmentEncodedKey)) {
            return new GeolocEncryptionKey($this->environmentEncodedKey, EncryptionKeyOrigin::EnvironmentVariable);
        }

        return match ($this->configuredStorageMode->resolve()) {
            ConfigurationStorageMode::Json => null,
            ConfigurationStorageMode::Database => $this->findInKeyFile(),
        };
    }

    /**
     * Call it in database mode only: GEOLOC_DATA_DIR is not resolved in json mode.
     */
    public function keyFilePath(): string
    {
        return ($this->geolocDataDirectoryProvider)()->path . '/' . self::KEY_FILE_NAME;
    }

    /**
     * Call it in database mode only. True for a file this process cannot read and for a link to nothing, which find() treats as no key.
     */
    public function keyFileExists(): bool
    {
        $keyFilePath = $this->keyFilePath();

        return is_file($keyFilePath) || is_link($keyFilePath);
    }

    private function findInKeyFile(): ?GeolocEncryptionKey
    {
        $keyFilePath = $this->keyFilePath();

        if (!file_exists($keyFilePath)) {
            return null;
        }

        try {
            $keyFileContents = $this->filesystem->readFile($keyFilePath);
        } catch (IOException) {
            throw InvalidEncryptionKeyException::unreadableFile($keyFilePath);
        }

        // "app:encryption:generate-key > encryption.key" ends the file with one line break.
        $encodedKey = str_ends_with($keyFileContents, "\n") ? substr($keyFileContents, 0, -1) : $keyFileContents;

        return new GeolocEncryptionKey($encodedKey, EncryptionKeyOrigin::DataDirectoryFile);
    }
}
