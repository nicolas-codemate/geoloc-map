<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\KeyManagement\Envelope;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

/**
 * Encrypts a content with GEOLOC_ENCRYPTION_KEY. Each caller gives its own additional authenticated data, so a content of one kind cannot pass as another.
 */
final readonly class ContentEncrypter
{
    public const string KEY_IDENTIFIER = 'geoloc_master';

    public function __construct(
        private EnvelopeEncrypterInterface $envelopeEncrypter,
        private EnvelopeDecrypterInterface $envelopeDecrypter,
    ) {
    }

    public function encrypt(string $plainContents, string $additionalAuthenticatedData): string
    {
        $envelope = $this->envelopeEncrypter->encrypt(self::KEY_IDENTIFIER, $plainContents, $additionalAuthenticatedData);

        return (string) $envelope;
    }

    /**
     * @throws KeyManagementExceptionInterface
     */
    public function decrypt(string $encryptedContents, string $additionalAuthenticatedData): string
    {
        $envelope = Envelope::fromBytes($encryptedContents);

        return $this->envelopeDecrypter->decrypt($envelope, $additionalAuthenticatedData);
    }
}
