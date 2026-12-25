<?php

declare(strict_types=1);

namespace App\Security;

use App\Enum\AdministratorPasswordHashOrigin;
use App\Enum\ConfigurationStorageMode;
use App\Exception\InvalidAdministratorPasswordHashException;
use App\Model\AdministratorPasswordHashValue;
use App\Repository\AdministratorPasswordRepository;
use App\Service\ConfiguredStorageMode;
use Closure;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

final readonly class AdministratorPasswordHash
{
    /**
     * The whole hash is checked, not only its prefix like password_get_info() does: a value cut at a "$" by
     * Compose, such as "$argon2id$v=19$m=65536,t=4,p=1", must be refused instead of failing every login.
     * PHP refuses a bcrypt cost outside 04-31.
     */
    private const string BCRYPT_HASH_PATTERN = '#^\$2[aby]\$(?:0[4-9]|[12]\d|3[01])\$[./A-Za-z0-9]{53}\z#';

    /**
     * libsodium only verifies version 19.
     */
    private const string ARGON2_HASH_PATTERN = '#^\$argon2(?:i|id)\$v=19\$m=\d+,t=\d+,p=\d+\$(?<salt>[A-Za-z0-9+/]+)\$(?<hash>[A-Za-z0-9+/]+)\z#';

    private const int ARGON2_MINIMUM_SALT_BYTES = 8;

    private const int ARGON2_MINIMUM_HASH_BYTES = 16;

    /**
     * @param Closure(): AdministratorPasswordRepository $administratorPasswordRepositoryProvider
     */
    public function __construct(
        #[Autowire(env: 'ADMIN_PASSWORD_HASH')]
        #[SensitiveParameter]
        private string $environmentHash,
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(AdministratorPasswordRepository::class)]
        private Closure $administratorPasswordRepositoryProvider,
    ) {
    }

    /**
     * A non-blank ADMIN_PASSWORD_HASH wins. In database mode only, the hash stored in the base comes next.
     * Read at each call, so a hash stored while the workers run is used without a restart.
     */
    public function findHash(): ?AdministratorPasswordHashValue
    {
        if ('' !== trim($this->environmentHash)) {
            return new AdministratorPasswordHashValue($this->environmentHash, AdministratorPasswordHashOrigin::EnvironmentVariable);
        }

        return match ($this->configuredStorageMode->resolve()) {
            ConfigurationStorageMode::Json => null,
            ConfigurationStorageMode::Database => $this->findStoredHash(),
        };
    }

    public function findRecognizedHash(): ?string
    {
        $passwordHash = $this->findHash();
        if (null === $passwordHash || !self::isRecognizedHash($passwordHash->hash)) {
            return null;
        }

        return $passwordHash->hash;
    }

    public function assertIsAbsentOrRecognized(): void
    {
        $passwordHash = $this->findHash();
        if (null === $passwordHash || self::isRecognizedHash($passwordHash->hash)) {
            return;
        }

        throw match ($passwordHash->origin) {
            AdministratorPasswordHashOrigin::EnvironmentVariable => InvalidAdministratorPasswordHashException::malformed(),
            AdministratorPasswordHashOrigin::Database => InvalidAdministratorPasswordHashException::malformedInDatabase(),
        };
    }

    private function findStoredHash(): ?AdministratorPasswordHashValue
    {
        $storedHash = ($this->administratorPasswordRepositoryProvider)()->findStoredPasswordHash();
        if (null === $storedHash) {
            return null;
        }

        return new AdministratorPasswordHashValue($storedHash, AdministratorPasswordHashOrigin::Database);
    }

    private static function isRecognizedHash(string $hash): bool
    {
        return self::isBcryptHash($hash) || self::isArgon2Hash($hash);
    }

    private static function isBcryptHash(string $hash): bool
    {
        return 1 === preg_match(self::BCRYPT_HASH_PATTERN, $hash);
    }

    /**
     * The length of an argon2 hash is free, so only a part of the cut tails is refused: a salt or a hash that
     * is not complete base64, or under the minimum libsodium accepts.
     */
    private static function isArgon2Hash(string $hash): bool
    {
        if (1 !== preg_match(self::ARGON2_HASH_PATTERN, $hash, $hashSegments)) {
            return false;
        }

        return self::isBase64OfAtLeast($hashSegments['salt'], self::ARGON2_MINIMUM_SALT_BYTES)
            && self::isBase64OfAtLeast($hashSegments['hash'], self::ARGON2_MINIMUM_HASH_BYTES);
    }

    private static function isBase64OfAtLeast(string $base64Segment, int $minimumByteCount): bool
    {
        $decodedSegment = base64_decode($base64Segment, true);

        return false !== $decodedSegment && strlen($decodedSegment) >= $minimumByteCount;
    }
}
