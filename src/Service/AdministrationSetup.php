<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\AdministrationSetupRefusalReason;
use App\Enum\DatabaseConfigurationState;
use App\Enum\EncryptionKeySetupRequirement;
use App\Exception\AdministrationSetupRefusedException;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\AdministrationSetupRequirements;
use App\Repository\AdministratorPasswordRepository;
use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use LogicException;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Throwable;

/**
 * Sets what a database mode installation lacks: the key file first, the password hash second, so a failure between
 * them leaves a key without a hash, which the next attempt completes by asking the password only.
 * Call it in database mode only, through a service closure.
 */
#[WithMonologChannel('admin_authentication')]
final readonly class AdministrationSetup
{
    private const string LOCK_NAME = 'administration-setup';

    private const int LOCK_MAXIMUM_WAIT_IN_SECONDS = 5;

    private const string KEY_FILE_TEMPORARY_PREFIX = '.tmp-encryption-key-';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private DatabaseConfigurationStateResolver $databaseConfigurationStateResolver,
        private StoredEncryptedData $storedEncryptedData,
        private GeolocEncryptionKeyChecker $geolocEncryptionKeyChecker,
        private GeolocEncryptionKeySource $geolocEncryptionKeySource,
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
        private AdministratorPasswordRepository $administratorPasswordRepository,
        private AdministrationSetupToken $administrationSetupToken,
        private PasswordHasherFactoryInterface $passwordHasherFactory,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    public function requirements(): AdministrationSetupRequirements
    {
        return match ($this->databaseConfigurationStateResolver->resolve()) {
            DatabaseConfigurationState::Configured => AdministrationSetupRequirements::closed(),
            DatabaseConfigurationState::PasswordHashMissing => new AdministrationSetupRequirements(EncryptionKeySetupRequirement::NotNeeded, asksPassword: true),
            DatabaseConfigurationState::EncryptionKeyMissing => new AdministrationSetupRequirements($this->resolveMissingEncryptionKeyRequirement(), asksPassword: false),
            DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing => new AdministrationSetupRequirements($this->resolveMissingEncryptionKeyRequirement(), asksPassword: true),
        };
    }

    /**
     * Give the requirements the page was built for, not requirements read again at submission: when they no longer hold,
     * the setup is refused, so a key shown in one browser is never replaced by a key saved from another.
     *
     * @throws AdministrationSetupRefusedException
     * @throws LogicException                      when a key or a password is given that the requirements do not ask, or one they ask is missing
     */
    public function complete(
        AdministrationSetupRequirements $expectedRequirements,
        #[SensitiveParameter] ?string $encodedEncryptionKey,
        #[SensitiveParameter] ?string $plainPassword,
        ?string $clientIp,
    ): void {
        try {
            $lock = (new LockFactory(new FlockStore($this->getExistingDataDirectoryPath())))->createLock(self::LOCK_NAME);

            BoundedLockWait::runWhileHeldOrThrow(
                $lock,
                $this->clock,
                self::LOCK_MAXIMUM_WAIT_IN_SECONDS,
                'administration setup',
                function () use ($expectedRequirements, $encodedEncryptionKey, $plainPassword, $clientIp): void {
                    $this->completeWhileHoldingTheLock($expectedRequirements, $encodedEncryptionKey, $plainPassword, $clientIp);
                },
            );
        } catch (LockConflictedException) {
            throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::AnotherSetupInProgress);
        } catch (IOException|LockExceptionInterface) {
            $this->logger->error('Administration setup failed: the lock of the data directory cannot be taken.');

            throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::NothingWritten);
        }
    }

    /**
     * Tells a key written by a previous attempt, whose password hash failed, from a key that was never saved.
     */
    public function isEncryptionKeyInUse(#[SensitiveParameter] string $encodedEncryptionKey): bool
    {
        try {
            $geolocEncryptionKey = $this->geolocEncryptionKeySource->find();
        } catch (InvalidEncryptionKeyException) {
            return false;
        }

        if (null === $geolocEncryptionKey) {
            return false;
        }

        return hash_equals($geolocEncryptionKey->encodedKey, trim($encodedEncryptionKey));
    }

    private function resolveMissingEncryptionKeyRequirement(): EncryptionKeySetupRequirement
    {
        if ($this->geolocEncryptionKeySource->keyFileExists()) {
            return EncryptionKeySetupRequirement::UnusableKeyFile;
        }

        if ($this->storedEncryptedData->exists()) {
            return EncryptionKeySetupRequirement::AskExisting;
        }

        return EncryptionKeySetupRequirement::GenerateNew;
    }

    /**
     * @throws AdministrationSetupRefusedException
     */
    private function completeWhileHoldingTheLock(
        AdministrationSetupRequirements $expectedRequirements,
        #[SensitiveParameter] ?string $encodedEncryptionKey,
        #[SensitiveParameter] ?string $plainPassword,
        ?string $clientIp,
    ): void {
        $currentRequirements = $this->requirements();
        if (!$currentRequirements->equals($expectedRequirements)) {
            throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::RequirementsChanged);
        }

        $encodedEncryptionKeyToWrite = $this->resolveEncryptionKeyToWrite($currentRequirements->encryptionKeyRequirement, $encodedEncryptionKey);
        $passwordHashToStore = $this->hashPasswordIfAsked($currentRequirements->asksPassword, $plainPassword);

        if (null !== $encodedEncryptionKeyToWrite) {
            $this->writeEncryptionKeyFile($encodedEncryptionKeyToWrite);
        }

        if (null !== $passwordHashToStore) {
            $this->storePasswordHash($passwordHashToStore, encryptionKeyWasWritten: null !== $encodedEncryptionKeyToWrite);
        }

        $this->deleteSetupToken();

        $this->logger->info('Administration configured.', ['client_ip' => $clientIp]);
    }

    /**
     * @throws AdministrationSetupRefusedException
     */
    private function resolveEncryptionKeyToWrite(EncryptionKeySetupRequirement $encryptionKeyRequirement, #[SensitiveParameter] ?string $encodedEncryptionKey): ?string
    {
        $encryptionKeyIsAsked = match ($encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::NotNeeded => false,
            EncryptionKeySetupRequirement::GenerateNew,
            EncryptionKeySetupRequirement::AskExisting => true,
            EncryptionKeySetupRequirement::UnusableKeyFile => $this->refuseUnusableKeyFile(),
        };

        if (!$encryptionKeyIsAsked) {
            if (null !== $encodedEncryptionKey) {
                throw new LogicException('The setup asks no encryption key: give null.');
            }

            return null;
        }

        if (null === $encodedEncryptionKey) {
            throw new LogicException('The setup asks an encryption key: give one.');
        }

        $trimmedEncodedEncryptionKey = trim($encodedEncryptionKey);
        $decodedEncryptionKey = $this->geolocEncryptionKeyChecker->decodeGivenKey($trimmedEncodedEncryptionKey)
            ?? throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::InvalidEncryptionKey);

        try {
            $encryptionKeyIsAccepted = match ($encryptionKeyRequirement) {
                EncryptionKeySetupRequirement::GenerateNew => true,
                EncryptionKeySetupRequirement::AskExisting => $this->storedEncryptedData->isReadableWith($decodedEncryptionKey),
            };
        } finally {
            sodium_memzero($decodedEncryptionKey);
        }

        if (!$encryptionKeyIsAccepted) {
            throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::EncryptionKeyDoesNotDecryptStoredData);
        }

        return $trimmedEncodedEncryptionKey;
    }

    /**
     * Refuses before the password hash too: a hash without a usable key is what the setup never leaves behind.
     *
     * @throws AdministrationSetupRefusedException
     */
    private function refuseUnusableKeyFile(): never
    {
        $this->logger->error('Administration setup refused: the encryption key file exists but holds no usable key, and the setup never replaces it. Fix the file or remove it.', ['key_file_path' => $this->geolocEncryptionKeySource->keyFilePath()]);

        throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::UnusableEncryptionKeyFile);
    }

    private function hashPasswordIfAsked(bool $asksPassword, #[SensitiveParameter] ?string $plainPassword): ?string
    {
        if (!$asksPassword) {
            if (null !== $plainPassword) {
                throw new LogicException('The setup asks no password: give null.');
            }

            return null;
        }

        if (null === $plainPassword || '' === $plainPassword) {
            throw new LogicException('The setup asks a password: give one.');
        }

        return $this->passwordHasherFactory->getPasswordHasher(InMemoryUser::class)->hash($plainPassword);
    }

    /**
     * Never replaces a key file, even one this process cannot read: the writer refuses any existing name.
     *
     * @throws AdministrationSetupRefusedException
     */
    private function writeEncryptionKeyFile(#[SensitiveParameter] string $encodedEncryptionKey): void
    {
        $keyFilePath = $this->geolocEncryptionKeySource->keyFilePath();

        try {
            $this->ownerOnlyFileWriter->writeThroughTemporaryFile($keyFilePath, self::KEY_FILE_TEMPORARY_PREFIX, $encodedEncryptionKey . "\n", overwrite: false);
        } catch (Throwable) {
            $this->logger->error('Administration setup failed: the encryption key file cannot be written.', ['key_file_path' => $keyFilePath]);

            throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::NothingWritten);
        }
    }

    /**
     * @throws AdministrationSetupRefusedException
     */
    private function storePasswordHash(#[SensitiveParameter] string $passwordHash, bool $encryptionKeyWasWritten): void
    {
        try {
            $this->administratorPasswordRepository->insertPasswordHash($passwordHash);
        } catch (DatabaseException) {
            $this->logger->error('Administration setup failed: the password hash cannot be stored in the database.');

            throw AdministrationSetupRefusedException::because(match ($encryptionKeyWasWritten) {
                true => AdministrationSetupRefusalReason::OnlyEncryptionKeyWritten,
                false => AdministrationSetupRefusalReason::NothingWritten,
            });
        }
    }

    /**
     * A token file left behind opens nothing once the setup is complete: failing to delete it does not refuse the setup.
     */
    private function deleteSetupToken(): void
    {
        try {
            $this->administrationSetupToken->delete();
        } catch (IOException) {
            $this->logger->warning('Administration configured, but the setup token file cannot be deleted.');
        }
    }

    /**
     * @throws IOException
     */
    private function getExistingDataDirectoryPath(): string
    {
        $dataDirectoryPath = ($this->geolocDataDirectoryProvider)()->path;
        // FlockStore would create a missing data directory, readable by everyone.
        if (!is_dir($dataDirectoryPath)) {
            throw new IOException('The data directory does not exist.', path: $dataDirectoryPath);
        }

        return $dataDirectoryPath;
    }
}
