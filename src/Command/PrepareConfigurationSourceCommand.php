<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationSource;
use App\Security\AdministratorPasswordHash;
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
#[AsCommand(name: 'app:configuration-source:prepare', description: 'Checks GEOLOC_CONFIG_SOURCE, checks GEOLOC_ENCRYPTION_KEY and ADMIN_PASSWORD_HASH and creates the data directory in database mode, and prints the source')]
final readonly class PrepareConfigurationSourceCommand
{
    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     * @param Closure(): GeolocEncryptionKeyChecker $geolocEncryptionKeyCheckerProvider
     * @param Closure(): AdministratorPasswordHash $administratorPasswordHashProvider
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

        $this->filesystem->mkdir(($this->geolocDataDirectoryProvider)()->path);
    }
}
