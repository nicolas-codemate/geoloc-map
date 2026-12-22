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
use App\Security\ThrowableLogDescriber;
use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use LogicException;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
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
    public const string UNSAVED_GENERATED_KEY_WARNING = "La clé de chiffrement affichée dans ce navigateur n'a pas été enregistrée\u{202F}: ne l'utilisez pas.";

    private const string LOCK_NAME = 'administration-setup';

    private const int LOCK_MAXIMUM_WAIT_IN_SECONDS = 5;

    private const string KEY_FILE_TEMPORARY_PREFIX = '.tmp-encryption-key-';

    public function __construct(
        private DatabaseConfigurationStateResolver $databaseConfigurationStateResolver,
        private StoredEncryptedData $storedEncryptedData,
        private GeolocEncryptionKeyChecker $geolocEncryptionKeyChecker,
        private GeolocEncryptionKeySource $geolocEncryptionKeySource,
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
        private AdministratorPasswordRepository $administratorPasswordRepository,
        private AdministrationSetupToken $administrationSetupToken,
        private PasswordHasherFactoryInterface $passwordHasherFactory,
        private DataDirectoryLock $dataDirectoryLock,
        private LoggerInterface $logger,
    ) {
    }

    public function requirements(): AdministrationSetupRequirements
    {
        return match ($this->databaseConfigurationStateResolver->resolve()) {
            DatabaseConfigurationState::Configured,
            DatabaseConfigurationState::PasswordHashMissingWithKeyVariable => AdministrationSetupRequirements::closed(),
            DatabaseConfigurationState::PasswordHashMissingWithKeyFile => new AdministrationSetupRequirements(EncryptionKeySetupRequirement::NotNeeded, asksPassword: true),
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
            $this->dataDirectoryLock->runWhileHeldOrThrow(
                self::LOCK_NAME,
                self::LOCK_MAXIMUM_WAIT_IN_SECONDS,
                'administration setup',
                function () use ($expectedRequirements, $encodedEncryptionKey, $plainPassword, $clientIp): void {
                    $this->completeWhileHoldingTheLock($expectedRequirements, $encodedEncryptionKey, $plainPassword, $clientIp);
                },
            );
        } catch (LockConflictedException) {
            throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::AnotherSetupInProgress);
        } catch (IOException|LockExceptionInterface $exception) {
            $this->logger->error(sprintf('Administration setup failed: the lock of the data directory cannot be taken (%s).', ThrowableLogDescriber::describe($exception)));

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

    /**
     * A key the setup page generated and showed that is not the key in use was never saved: whoever copied it must not use it.
     */
    public function isUnsavedGeneratedKey(#[SensitiveParameter] ?string $generatedEncodedEncryptionKey): bool
    {
        if (null === $generatedEncodedEncryptionKey) {
            return false;
        }

        return !$this->isEncryptionKeyInUse($generatedEncodedEncryptionKey);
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
        return match ($encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::NotNeeded => self::expectNoEncryptionKey($encodedEncryptionKey),
            EncryptionKeySetupRequirement::UnusableKeyFile => $this->refuseUnusableKeyFile(),
            EncryptionKeySetupRequirement::GenerateNew => $this->checkGivenEncryptionKey($encodedEncryptionKey, static fn (): bool => true),
            EncryptionKeySetupRequirement::AskExisting => $this->checkGivenEncryptionKey($encodedEncryptionKey, $this->storedEncryptedData->isReadableWith(...)),
        };
    }

    private static function expectNoEncryptionKey(#[SensitiveParameter] ?string $encodedEncryptionKey): null
    {
        if (null !== $encodedEncryptionKey) {
            throw new LogicException('The setup asks no encryption key: give null.');
        }

        return null;
    }

    /**
     * Returns the given key without its surrounding blanks.
     *
     * @param Closure(string): bool $isAcceptedDecodedKey receives the 32 bytes of the key, wiped once it returns
     *
     * @throws AdministrationSetupRefusedException
     */
    private function checkGivenEncryptionKey(#[SensitiveParameter] ?string $encodedEncryptionKey, Closure $isAcceptedDecodedKey): string
    {
        if (null === $encodedEncryptionKey) {
            throw new LogicException('The setup asks an encryption key: give one.');
        }

        $trimmedEncodedEncryptionKey = trim($encodedEncryptionKey);
        $decodedEncryptionKey = $this->geolocEncryptionKeyChecker->decodeGivenKey($trimmedEncodedEncryptionKey)
            ?? throw AdministrationSetupRefusedException::because(AdministrationSetupRefusalReason::InvalidEncryptionKey);

        try {
            $encryptionKeyIsAccepted = $isAcceptedDecodedKey($decodedEncryptionKey);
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
        } catch (Throwable $exception) {
            $this->logger->error(
                sprintf('Administration setup failed: the encryption key file cannot be written (%s).', ThrowableLogDescriber::describe($exception)),
                ['key_file_path' => $keyFilePath],
            );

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
        } catch (DatabaseException $exception) {
            $this->logger->error(sprintf('Administration setup failed: the password hash cannot be stored in the database (%s).', ThrowableLogDescriber::describe($exception)));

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
        } catch (IOException $exception) {
            $this->logger->warning(sprintf('Administration configured, but the setup token file cannot be deleted (%s).', ThrowableLogDescriber::describe($exception)));
        }
    }
}
