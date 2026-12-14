<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationStorageMode;
use App\Model\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

#[AsCommand(name: 'app:backup:list', description: 'Lists the backups of the configuration, newest first')]
final readonly class ListConfigurationBackupsCommand
{
    /**
     * @param Closure(): ConfigurationBackupStore $configurationBackupStoreProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]
        private string $configuredStorageModeValue,
        #[AutowireServiceClosure(ConfigurationBackupStore::class)]
        private Closure $configurationBackupStoreProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $configurationStorageMode = ConfigurationStorageMode::fromEnvironmentValue($this->configuredStorageModeValue);
        if (!$configurationStorageMode->storesConfigurationInDatabase()) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup.');

            return Command::FAILURE;
        }

        $backups = ($this->configurationBackupStoreProvider)()->list();
        if ([] === $backups) {
            $io->note('No backup yet.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Id', 'Created (UTC)', 'Reason', 'Maps', 'Size (bytes)'],
            array_map(
                static fn (ConfigurationBackup $backup): array => [
                    $backup->id,
                    $backup->createdAt->format('Y-m-d H:i:s'),
                    $backup->reason->value,
                    $backup->mapCount,
                    $backup->sizeInBytes,
                ],
                $backups,
            ),
        );

        return Command::SUCCESS;
    }
}
