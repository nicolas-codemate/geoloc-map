<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\AdministratorPassword;
use App\Enum\ConfigurationStorageMode;
use App\Enum\DatabaseConfigurationState;
use App\Enum\DocumentationSection;
use App\Exception\InvalidAdministratorPasswordHashException;
use App\Exception\InvalidBackupDestinationException;
use App\Exception\InvalidBackupRetentionCountException;
use App\Exception\InvalidConfigurationStorageModeException;
use App\Exception\InvalidEncryptionKeyException;
use App\Exception\UnreadableDatabaseException;
use App\Security\AdministratorPasswordHash;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfiguredBackupDestinations;
use App\Service\ConfiguredBackupEmailDestination;
use App\Service\ConfiguredStorageMode;
use App\Service\DatabaseConfigurationStateResolver;
use App\Service\DataDirectoryMountCheck;
use App\Service\GeolocDataDirectory;
use App\Service\GeolocEncryptionKeyChecker;
use App\Service\GeolocEncryptionKeySource;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Prints only the storage mode name on stdout: the container entrypoint reads it to decide whether to migrate and import.
 * A configuration error goes to stderr as one raw line, the same as in the documentation so that a search in the container logs finds it,
 * and exits with 1, which stops the container start. A missing key or password hash does not: the container starts not configured yet,
 * and stderr says what is missing.
 */
#[AsCommand(name: 'app:configuration:prepare-source', description: 'Checks GEOLOC_CONFIG_STORAGE, checks GEOLOC_ENCRYPTION_KEY, ADMIN_PASSWORD_HASH, GEOLOC_BACKUP_RETENTION_COUNT, GEOLOC_BACKUP_DESTINATIONS, GEOLOC_BACKUP_EMAIL_RECIPIENTS, GEOLOC_BACKUP_EMAIL_SENDER and MAILER_DSN and creates the data directory in database mode, and prints the configuration storage mode')]
final readonly class PrepareConfigurationStorageModeCommand
{
    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     * @param Closure(): GeolocEncryptionKeyChecker $geolocEncryptionKeyCheckerProvider
     * @param Closure(): GeolocEncryptionKeySource $geolocEncryptionKeySourceProvider
     * @param Closure(): AdministratorPasswordHash $administratorPasswordHashProvider
     * @param Closure(): ConfigurationBackupRetentionCount $configurationBackupRetentionCountProvider
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     * @param Closure(): ConfiguredBackupEmailDestination $configuredBackupEmailDestinationProvider
     * @param Closure(): DatabaseConfigurationStateResolver $databaseConfigurationStateResolverProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
        #[AutowireServiceClosure(GeolocEncryptionKeyChecker::class)]
        private Closure $geolocEncryptionKeyCheckerProvider,
        #[AutowireServiceClosure(GeolocEncryptionKeySource::class)]
        private Closure $geolocEncryptionKeySourceProvider,
        #[AutowireServiceClosure(AdministratorPasswordHash::class)]
        private Closure $administratorPasswordHashProvider,
        #[AutowireServiceClosure(ConfigurationBackupRetentionCount::class)]
        private Closure $configurationBackupRetentionCountProvider,
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private Closure $configuredBackupDestinationsProvider,
        #[AutowireServiceClosure(ConfiguredBackupEmailDestination::class)]
        private Closure $configuredBackupEmailDestinationProvider,
        #[AutowireServiceClosure(DatabaseConfigurationStateResolver::class)]
        private Closure $databaseConfigurationStateResolverProvider,
        private DataDirectoryMountCheck $dataDirectoryMountCheck,
        private Filesystem $filesystem,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $errorIo = $io->getErrorStyle();

        try {
            $configurationStorageMode = $this->configuredStorageMode->resolve();

            match ($configurationStorageMode) {
                ConfigurationStorageMode::Json => null,
                ConfigurationStorageMode::Database => $this->prepareDatabaseStorageMode($errorIo),
            };
        } catch (
            InvalidConfigurationStorageModeException
            |InvalidEncryptionKeyException
            |InvalidAdministratorPasswordHashException
            |InvalidBackupRetentionCountException
            |InvalidBackupDestinationException
            |UnreadableDatabaseException
            |RuntimeException $configurationException
        ) {
            $errorIo->writeln($configurationException->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        } catch (IOException) {
            $errorIo->writeln('GEOLOC_DATA_DIR cannot be created: check that its parent directory exists and is writable.', OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        $io->writeln($configurationStorageMode->value);

        return Command::SUCCESS;
    }

    private function prepareDatabaseStorageMode(SymfonyStyle $errorIo): void
    {
        ($this->geolocEncryptionKeyCheckerProvider)()->assertIsAbsentOrValid();
        ($this->administratorPasswordHashProvider)()->assertIsAbsentOrRecognized();
        ($this->configurationBackupRetentionCountProvider)()->resolve();
        ($this->configuredBackupDestinationsProvider)()->resolve();
        ($this->configuredBackupEmailDestinationProvider)()->assertMailerTransportIsUsable();

        $dataDirectoryPath = ($this->geolocDataDirectoryProvider)()->path;
        $this->filesystem->mkdir($dataDirectoryPath);

        $notConfiguredYetMessage = $this->describeNotConfiguredYetState(($this->databaseConfigurationStateResolverProvider)()->resolve());
        if (null !== $notConfiguredYetMessage) {
            $errorIo->writeln($notConfiguredYetMessage, OutputInterface::OUTPUT_RAW);
        }

        if (false === $this->dataDirectoryMountCheck->isMountPoint($dataDirectoryPath)) {
            $errorIo->writeln(sprintf(
                'The data directory "%s" is not a mount point: replacing the container, as an update does, loses the base, the administrator password and the encryption key it holds. Mount a named volume or a host directory there (see %s).',
                $dataDirectoryPath,
                DocumentationSection::DataDirectory->pointer(),
            ), OutputInterface::OUTPUT_RAW);
        }

        $keyFilePath = ($this->geolocEncryptionKeySourceProvider)()->keyFilePath();
        if ($this->isOpenToOtherUsers($keyFilePath)) {
            $errorIo->writeln(sprintf(
                'The key file "%s" is open to other users of the server: run "chmod 600" on it so that only its owner can read it (see %s).',
                $keyFilePath,
                DocumentationSection::EncryptionKey->pointer(),
            ), OutputInterface::OUTPUT_RAW);
        }
    }

    private function describeNotConfiguredYetState(DatabaseConfigurationState $databaseConfigurationState): ?string
    {
        $missingEncryptionKey = sprintf('no encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "%s"', ($this->geolocEncryptionKeySourceProvider)()->keyFilePath());
        $missingPasswordHash = sprintf('no password hash in ADMIN_PASSWORD_HASH nor in the "%s" table of the base', AdministratorPassword::TABLE_NAME);
        $documentationPointer = DocumentationSection::NotConfiguredYet->pointer();

        return match ($databaseConfigurationState) {
            DatabaseConfigurationState::Configured => null,
            DatabaseConfigurationState::PasswordHashMissingWithKeyVariable => sprintf(
                'Administration disabled: %s. The maps are served. With the key in GEOLOC_ENCRYPTION_KEY, no setup address is printed: to enable the administration, set ADMIN_PASSWORD_HASH (see %s).',
                $missingPasswordHash,
                $documentationPointer,
            ),
            DatabaseConfigurationState::PasswordHashMissingWithKeyFile => sprintf(
                'Administration disabled: %s. The maps are served. To set the administrator password, open the "Setup address" printed in the logs of the web container (see %s).',
                $missingPasswordHash,
                $documentationPointer,
            ),
            DatabaseConfigurationState::EncryptionKeyMissing => sprintf(
                'Not configured yet: %s. No map is served. To set the key, open the "Setup address" printed in the logs of the web container (see %s).',
                $missingEncryptionKey,
                $documentationPointer,
            ),
            DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing => sprintf(
                'Not configured yet: %s, and %s. No map is served. To set the key and the administrator password, open the "Setup address" printed in the logs of the web container (see %s).',
                $missingEncryptionKey,
                $missingPasswordHash,
                $documentationPointer,
            ),
        };
    }

    /**
     * Only the bits of the other users count: the ACL that the entrypoint sets on var/ makes the group bits of a 0600 file read "rw".
     */
    private function isOpenToOtherUsers(string $filePath): bool
    {
        if (!is_file($filePath)) {
            return false;
        }

        $filePermissions = fileperms($filePath);

        return false !== $filePermissions && 0 !== ($filePermissions & 0o007);
    }
}
