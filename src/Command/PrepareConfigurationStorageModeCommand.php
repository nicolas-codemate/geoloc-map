<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationStorageMode;
use App\Security\AdministratorPasswordHash;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfiguredBackupDestinations;
use App\Service\ConfiguredBackupEmailDestination;
use App\Service\GeolocDataDirectory;
use App\Service\GeolocEncryptionKeyChecker;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Prints only the storage mode name on stdout: the container entrypoint reads it to decide whether to migrate and import.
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
        #[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]
        private string $configuredStorageModeValue,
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

    public function __invoke(OutputInterface $output): int
    {
        $configurationStorageMode = ConfigurationStorageMode::fromEnvironmentValue($this->configuredStorageModeValue);

        match ($configurationStorageMode) {
            ConfigurationStorageMode::Json => null,
            ConfigurationStorageMode::Database => $this->prepareDatabaseStorageMode(),
        };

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
