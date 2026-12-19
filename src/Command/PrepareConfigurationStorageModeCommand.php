<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationStorageMode;
use App\Exception\InvalidAdministratorPasswordHashException;
use App\Exception\InvalidBackupDestinationException;
use App\Exception\InvalidBackupEmailConfigurationException;
use App\Exception\InvalidBackupRetentionCountException;
use App\Exception\InvalidConfigurationStorageModeException;
use App\Exception\InvalidEncryptionKeyException;
use App\Security\AdministratorPasswordHash;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfiguredBackupDestinations;
use App\Service\ConfiguredBackupEmailDestination;
use App\Service\ConfiguredStorageMode;
use App\Service\GeolocDataDirectory;
use App\Service\GeolocEncryptionKeyChecker;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Prints only the storage mode name on stdout: the container entrypoint reads it to decide whether to migrate and import.
 * A configuration error goes to stderr and exits with 1, which stops the container start.
 */
#[AsCommand(name: 'app:configuration:prepare-source', description: 'Checks GEOLOC_CONFIG_STORAGE, checks GEOLOC_ENCRYPTION_KEY, ADMIN_PASSWORD_HASH, GEOLOC_BACKUP_RETENTION_COUNT, GEOLOC_BACKUP_DESTINATIONS, GEOLOC_BACKUP_EMAIL_RECIPIENTS, GEOLOC_BACKUP_EMAIL_SENDER and MAILER_DSN and creates the data directory in database mode, and prints the configuration storage mode')]
final readonly class PrepareConfigurationStorageModeCommand
{
    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     * @param Closure(): GeolocEncryptionKeyChecker $geolocEncryptionKeyCheckerProvider
     * @param Closure(): AdministratorPasswordHash $administratorPasswordHashProvider
     * @param Closure(): ConfigurationBackupRetentionCount $configurationBackupRetentionCountProvider
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     * @param Closure(): ConfiguredBackupEmailDestination $configuredBackupEmailDestinationProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
        #[AutowireServiceClosure(GeolocEncryptionKeyChecker::class)]
        private Closure $geolocEncryptionKeyCheckerProvider,
        #[AutowireServiceClosure(AdministratorPasswordHash::class)]
        private Closure $administratorPasswordHashProvider,
        #[AutowireServiceClosure(ConfigurationBackupRetentionCount::class)]
        private Closure $configurationBackupRetentionCountProvider,
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private Closure $configuredBackupDestinationsProvider,
        #[AutowireServiceClosure(ConfiguredBackupEmailDestination::class)]
        private Closure $configuredBackupEmailDestinationProvider,
        private Filesystem $filesystem,
    ) {
    }

    public function __invoke(SymfonyStyle $io, OutputInterface $output): int
    {
        $errorIo = $io->getErrorStyle();

        try {
            $configurationStorageMode = $this->configuredStorageMode->resolve();

            match ($configurationStorageMode) {
                ConfigurationStorageMode::Json => null,
                ConfigurationStorageMode::Database => $this->prepareDatabaseStorageMode(),
            };
        } catch (
            InvalidConfigurationStorageModeException
            |InvalidEncryptionKeyException
            |InvalidAdministratorPasswordHashException
            |InvalidBackupRetentionCountException
            |InvalidBackupDestinationException
            |InvalidBackupEmailConfigurationException
            |RuntimeException $configurationException
        ) {
            $errorIo->error(OutputFormatter::escape($configurationException->getMessage()));

            return Command::FAILURE;
        } catch (IOException) {
            $errorIo->error('GEOLOC_DATA_DIR cannot be created: check that its parent directory exists and is writable.');

            return Command::FAILURE;
        }

        $output->writeln($configurationStorageMode->value);

        return Command::SUCCESS;
    }

    private function prepareDatabaseStorageMode(): void
    {
        ($this->geolocEncryptionKeyCheckerProvider)()->assertKeyIsValid();
        ($this->administratorPasswordHashProvider)()->assertIsAbsentOrRecognized();
        ($this->configurationBackupRetentionCountProvider)()->resolve();
        ($this->configuredBackupDestinationsProvider)()->resolve();
        ($this->configuredBackupEmailDestinationProvider)()->assertMailerTransportIsUsable();

        $this->filesystem->mkdir(($this->geolocDataDirectoryProvider)()->path);
    }
}
