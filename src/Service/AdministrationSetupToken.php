<?php

declare(strict_types=1);

namespace App\Service;

use Closure;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The one-time token of the setup address. Only its SHA-256 is stored, in a file of the data directory, so that every
 * worker thread checks the same token and the file alone opens nothing. Call it in database mode only.
 */
final readonly class AdministrationSetupToken
{
    public const string TOKEN_HASH_FILE_NAME = 'setup-token.sha256';

    private const string TOKEN_HASH_TEMPORARY_FILE_PREFIX = '.' . self::TOKEN_HASH_FILE_NAME . '.tmp-';

    private const int TOKEN_RANDOM_BYTE_COUNT = 32;

    private const string TOKEN_HASH_ALGORITHM = 'sha256';

    private const string TOKEN_HASH_PATTERN = '/\A[0-9a-f]{64}\z/';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
        private Filesystem $filesystem,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    /**
     * Returns a new token and stores its hash: the token of the previous start stops working.
     *
     * @throws IOException
     */
    public function generate(): string
    {
        $token = sodium_bin2base64(random_bytes(self::TOKEN_RANDOM_BYTE_COUNT), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        $this->ownerOnlyFileWriter->writeThroughTemporaryFile($this->getTokenHashFilePath(), self::TOKEN_HASH_TEMPORARY_FILE_PREFIX, self::hashToken($token), overwrite: true);

        return $token;
    }

    public function isValid(#[SensitiveParameter] string $token): bool
    {
        $currentTokenHash = $this->currentTokenHash();
        if (null === $currentTokenHash) {
            return false;
        }

        return self::matches($token, $currentTokenHash);
    }

    public static function matches(#[SensitiveParameter] string $token, string $tokenHash): bool
    {
        return hash_equals($tokenHash, self::hashToken($token));
    }

    /**
     * Returns null when no token was generated, or when the file cannot be read or holds something else than a SHA-256.
     */
    public function currentTokenHash(): ?string
    {
        try {
            $storedTokenHash = $this->filesystem->readFile($this->getTokenHashFilePath());
        } catch (IOException) {
            return null;
        }

        if (1 !== preg_match(self::TOKEN_HASH_PATTERN, $storedTokenHash)) {
            return null;
        }

        return $storedTokenHash;
    }

    /**
     * Does nothing when no token was generated.
     *
     * @throws IOException
     */
    public function delete(): void
    {
        $this->filesystem->remove($this->getTokenHashFilePath());
    }

    private static function hashToken(#[SensitiveParameter] string $token): string
    {
        return hash(self::TOKEN_HASH_ALGORITHM, $token);
    }

    private function getTokenHashFilePath(): string
    {
        return ($this->geolocDataDirectoryProvider)()->path . '/' . self::TOKEN_HASH_FILE_NAME;
    }
}
