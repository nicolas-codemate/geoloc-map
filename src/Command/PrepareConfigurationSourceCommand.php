<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationSource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Prints only the source name on stdout: the container entrypoint reads it to decide whether to migrate and import.
 */
#[AsCommand(name: 'app:configuration-source:prepare', description: 'Checks GEOLOC_CONFIG_SOURCE, creates the data directory in database mode and prints the source')]
final readonly class PrepareConfigurationSourceCommand
{
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_SOURCE')]
        private string $configuredSourceValue,
        #[Autowire(env: 'project_path:GEOLOC_DATA_DIR')]
        private string $dataDirectory,
        private Filesystem $filesystem,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $configurationSource = ConfigurationSource::fromEnvironmentValue($this->configuredSourceValue);

        match ($configurationSource) {
            ConfigurationSource::Json => null,
            ConfigurationSource::Database => $this->filesystem->mkdir($this->dataDirectory),
        };

        $output->writeln($configurationSource->value);

        return Command::SUCCESS;
    }
}
