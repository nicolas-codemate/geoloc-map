<?php

declare(strict_types=1);

namespace App\Security;

use App\Exception\InvalidAdministratorPasswordHashException;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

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

    public function __construct(
        #[Autowire(env: 'ADMIN_PASSWORD_HASH')]
        #[SensitiveParameter]
        private string $configuredHash,
    ) {
    }

    public function isConfigured(): bool
    {
        return '' !== trim($this->configuredHash);
    }

    public function isRecognized(): bool
    {
        return $this->isBcryptHash() || $this->isArgon2Hash();
    }

    public function assertIsAbsentOrRecognized(): void
    {
        if ($this->isConfigured() && !$this->isRecognized()) {
            throw InvalidAdministratorPasswordHashException::malformed();
        }
    }

    private function isBcryptHash(): bool
    {
        return 1 === preg_match(self::BCRYPT_HASH_PATTERN, $this->configuredHash);
    }

    /**
     * The length of an argon2 hash is free, so only a part of the cut tails is refused: a salt or a hash that
     * is not complete base64, or under the minimum libsodium accepts.
     */
    private function isArgon2Hash(): bool
    {
        if (1 !== preg_match(self::ARGON2_HASH_PATTERN, $this->configuredHash, $hashSegments)) {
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
