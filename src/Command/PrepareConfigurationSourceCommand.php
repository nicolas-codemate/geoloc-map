<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationSource;
use App\Security\AdministratorPasswordHash;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfiguredBackupDestinations;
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
 * Prints only the source name on stdout: the container entrypoint reads it to decide whether to migrate and import.
 */
#[AsCommand(name: 'app:configuration-source:prepare', description: 'Checks GEOLOC_CONFIG_SOURCE, checks GEOLOC_ENCRYPTION_KEY, ADMIN_PASSWORD_HASH, GEOLOC_BACKUP_RETENTION_COUNT and GEOLOC_BACKUP_DESTINATIONS and creates the data directory in database mode, and prints the source')]
final readonly class PrepareConfigurationSourceCommand
{
    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     * @param Closure(): GeolocEncryptionKeyChecker $geolocEncryptionKeyCheckerProvider
     * @param Closure(): AdministratorPasswordHash $administratorPasswordHashProvider
     * @param Closure(): ConfigurationBackupRetentionCount $configurationBackupRetentionCountProvider
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_SOURCE')]
        private string $configuredSourceValue,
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
        private Filesystem $filesystem,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $configurationSource = ConfigurationSource::fromEnvironmentValue($this->configuredSourceValue);

        match ($configurationSource) {
            ConfigurationSource::Json => null,
            ConfigurationSource::Database => $this->prepareDatabaseSource(),
        };

        $output->writeln($configurationSource->value);

        return Command::SUCCESS;
    }

    private function prepareDatabaseSource(): void
    {
        ($this->geolocEncryptionKeyCheckerProvider)()->assertKeyIsValid();
        ($this->administratorPasswordHashProvider)()->assertIsAbsentOrRecognized();
        ($this->configurationBackupRetentionCountProvider)()->resolve();
        ($this->configuredBackupDestinationsProvider)()->resolve();

        $this->filesystem->mkdir(($this->geolocDataDirectoryProvider)()->path);
    }
}
