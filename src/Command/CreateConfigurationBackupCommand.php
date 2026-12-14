<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationStorageMode;
use App\Model\ConfigurationBackupRecordingResult;
use App\Service\ConfigurationBackupRecorder;
use Closure;
use LogicException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

#[AsCommand(name: 'app:backup:create', description: 'Writes an encrypted backup of the stored configuration, unless it is identical to the newest backup')]
final readonly class CreateConfigurationBackupCommand
{
    /**
     * @param Closure(): ConfigurationBackupRecorder $configurationBackupRecorderProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]
        private string $configuredStorageModeValue,
        #[AutowireServiceClosure(ConfigurationBackupRecorder::class)]
        private Closure $configurationBackupRecorderProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $configurationStorageMode = ConfigurationStorageMode::fromEnvironmentValue($this->configuredStorageModeValue);
        if (!$configurationStorageMode->storesConfigurationInDatabase()) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to back up.');

            return Command::FAILURE;
        }

        $recordingResult = ($this->configurationBackupRecorderProvider)()->record(ConfigurationBackupReason::Manual);

        switch ($recordingResult->status) {
            case ConfigurationBackupRecordingStatus::Created:
                $io->success(sprintf('Backup %s created.', $this->getBackupId($recordingResult)));

                return Command::SUCCESS;
            case ConfigurationBackupRecordingStatus::IdenticalToNewest:
                $io->note(sprintf('The configuration is identical to backup %s: no file written.', $this->getBackupId($recordingResult)));

                return Command::SUCCESS;
            case ConfigurationBackupRecordingStatus::EmptyConfiguration:
                $io->note('The configuration holds no map: no file written.');

                return Command::SUCCESS;
            case ConfigurationBackupRecordingStatus::UnreadableConfiguration:
                $io->listing(array_map(OutputFormatter::escape(...), $recordingResult->unreadableObjectLabels));
                $io->error(sprintf(
                    'No backup written: %d object(s) cannot be decrypted. Check GEOLOC_ENCRYPTION_KEY.',
                    count($recordingResult->unreadableObjectLabels),
                ));

                return Command::FAILURE;
            case ConfigurationBackupRecordingStatus::Failed:
                $io->error('No backup written: the error is logged.');

                return Command::FAILURE;
        }
    }

    private function getBackupId(ConfigurationBackupRecordingResult $recordingResult): string
    {
        return $recordingResult->backup->id ?? throw new LogicException('A created or identical backup recording always holds its backup.');
    }
}
