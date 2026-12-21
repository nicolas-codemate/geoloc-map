<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\UnreadableConfigurationBackupException;
use App\Repository\MapDefinitionRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\JsonType;
use Doctrine\DBAL\Types\Types;
use SensitiveParameter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\Bridge\DoctrineDbal\EncryptedType;
use Symfony\Component\KeyManagement\EnvelopeEncrypter;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\KeyManagement\KeyLoader\InMemoryKeyLoader;
use Symfony\Component\KeyManagement\Local\SodiumKms;

/**
 * The encrypted query parameters of the base and the backup files of the data directory. Call it in database mode only.
 */
final readonly class StoredEncryptedData
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private ConfigurationBackupStore $configurationBackupStore,
        private Connection $connection,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * A base whose objects have no query parameters holds no encrypted value, but its backups do.
     */
    public function exists(): bool
    {
        return $this->mapDefinitionRepository->hasStoredEncryptedQueryParameters() || [] !== $this->configurationBackupStore->list();
    }

    /**
     * Decrypts with the given key, never with the key in use. Every encrypted value of the base must decrypt; a base
     * without any needs one backup file that decrypts, since the backups directory can hold backups of two successive keys.
     */
    public function isReadableWith(#[SensitiveParameter] string $decodedEncryptionKey): bool
    {
        $candidateEnvelopeEncrypter = new EnvelopeEncrypter(new SodiumKms(new InMemoryKeyLoader([ContentEncrypter::KEY_IDENTIFIER => $decodedEncryptionKey])));

        $storedQueryParameters = $this->mapDefinitionRepository->findStoredEncryptedQueryParameters();
        if ([] !== $storedQueryParameters) {
            return $this->areAllQueryParametersReadable($storedQueryParameters, $candidateEnvelopeEncrypter);
        }

        return $this->isAnyBackupReadable($candidateEnvelopeEncrypter);
    }

    /**
     * @param list<mixed> $storedQueryParameters
     */
    private function areAllQueryParametersReadable(array $storedQueryParameters, EnvelopeEncrypter $candidateEnvelopeEncrypter): bool
    {
        // Built like the geoloc_encrypted_json type of key_management.yaml: its key and its parent type name are authenticated with every value.
        $candidateQueryParametersType = new EncryptedType(new JsonType(), $candidateEnvelopeEncrypter, ContentEncrypter::KEY_IDENTIFIER, Types::JSON);
        $databasePlatform = $this->connection->getDatabasePlatform();

        foreach ($storedQueryParameters as $storedQueryParameterValue) {
            try {
                $candidateQueryParametersType->convertToPHPValue($storedQueryParameterValue, $databasePlatform);
            } catch (KeyManagementExceptionInterface|ConversionException) {
                return false;
            }
        }

        return true;
    }

    private function isAnyBackupReadable(EnvelopeEncrypter $candidateEnvelopeEncrypter): bool
    {
        $candidateFileEncrypter = new FileEncrypter(new ContentEncrypter($candidateEnvelopeEncrypter, $candidateEnvelopeEncrypter), $this->filesystem);

        foreach ($this->configurationBackupStore->list() as $configurationBackup) {
            try {
                $encryptedContents = $this->configurationBackupStore->readEncryptedContentsUnlessDeleted($configurationBackup->id);
            } catch (UnreadableConfigurationBackupException) {
                continue;
            }

            if (null === $encryptedContents) {
                continue;
            }

            try {
                $candidateFileEncrypter->decryptContents($encryptedContents);
            } catch (KeyManagementExceptionInterface) {
                continue;
            }

            return true;
        }

        return false;
    }
}
