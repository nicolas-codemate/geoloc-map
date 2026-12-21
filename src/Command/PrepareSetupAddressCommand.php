<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationStorageMode;
use App\Enum\EncryptionKeySetupRequirement;
use App\Exception\InvalidConfigurationStorageModeException;
use App\Exception\UnreadableDatabaseException;
use App\Model\AdministrationSetupAddress;
use App\Model\AdministrationSetupRequirements;
use App\Service\AdministrationSetup;
use App\Service\AdministrationSetupToken;
use App\Service\ConfiguredStorageMode;
use App\Service\GeolocEncryptionKeySource;
use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * Run by the web container at each start: the address it prints is the only place the token appears.
 * Its lines are written at the quiet verbosity, so a quiet SHELL_VERBOSITY does not hide the address.
 */
#[AsCommand(name: 'app:setup:prepare-address', description: 'In database mode not configured yet, generates a new one-time token and prints the address of the setup page')]
final readonly class PrepareSetupAddressCommand
{
    private const int ALWAYS_SHOWN_RAW_LINE = OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET;

    /**
     * @param Closure(): AdministrationSetup      $administrationSetupProvider
     * @param Closure(): AdministrationSetupToken $administrationSetupTokenProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(AdministrationSetup::class)]
        private Closure $administrationSetupProvider,
        #[AutowireServiceClosure(AdministrationSetupToken::class)]
        private Closure $administrationSetupTokenProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $errorIo = $io->getErrorStyle();

        try {
            $configurationStorageMode = $this->configuredStorageMode->resolve();
        } catch (InvalidConfigurationStorageModeException $invalidConfigurationStorageModeException) {
            $errorIo->writeln($invalidConfigurationStorageModeException->getMessage(), self::ALWAYS_SHOWN_RAW_LINE);

            return Command::FAILURE;
        }

        return match ($configurationStorageMode) {
            ConfigurationStorageMode::Json => $this->refuseInJsonMode($errorIo),
            ConfigurationStorageMode::Database => $this->prepareInDatabaseMode($io, $errorIo),
        };
    }

    private function refuseInJsonMode(SymfonyStyle $errorIo): int
    {
        $errorIo->writeln('No setup address in json mode: the administration exists in database mode only.', self::ALWAYS_SHOWN_RAW_LINE);

        return Command::FAILURE;
    }

    private function prepareInDatabaseMode(SymfonyStyle $io, SymfonyStyle $errorIo): int
    {
        try {
            $requirements = ($this->administrationSetupProvider)()->requirements();
        } catch (UnreadableDatabaseException|DatabaseException) {
            $errorIo->writeln('No setup address: the base cannot be read.', self::ALWAYS_SHOWN_RAW_LINE);

            return Command::FAILURE;
        }

        $administrationSetupToken = ($this->administrationSetupTokenProvider)();

        if ($requirements->isClosed()) {
            return $this->deleteLeftoverToken($administrationSetupToken, $errorIo);
        }

        try {
            $token = $administrationSetupToken->generate();
        } catch (IOException) {
            $errorIo->writeln(sprintf(
                'No setup address: the file "%s" cannot be written in the data directory.',
                AdministrationSetupToken::TOKEN_HASH_FILE_NAME,
            ), self::ALWAYS_SHOWN_RAW_LINE);

            return Command::FAILURE;
        }

        $setupAddress = AdministrationSetupAddress::build($this->readServerName(), $token);

        $io->writeln(sprintf('Setup address, valid until the next start: %s', $setupAddress->url), self::ALWAYS_SHOWN_RAW_LINE);
        $io->writeln($this->describeWhatThePageAsks($requirements), self::ALWAYS_SHOWN_RAW_LINE);
        if ($setupAddress->usesHostPlaceholder) {
            $io->writeln(sprintf(
                'SERVER_NAME names no host: replace %s with the public address of the site.',
                AdministrationSetupAddress::HOST_PLACEHOLDER,
            ), self::ALWAYS_SHOWN_RAW_LINE);
        }

        return Command::SUCCESS;
    }

    private function deleteLeftoverToken(AdministrationSetupToken $administrationSetupToken, SymfonyStyle $errorIo): int
    {
        try {
            $administrationSetupToken->delete();
        } catch (IOException) {
            $errorIo->writeln(sprintf(
                'The administration is configured, but the file "%s" of the data directory cannot be deleted.',
                AdministrationSetupToken::TOKEN_HASH_FILE_NAME,
            ), self::ALWAYS_SHOWN_RAW_LINE);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function describeWhatThePageAsks(AdministrationSetupRequirements $requirements): string
    {
        return match ($requirements->encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::NotNeeded => self::describePageTasks(null, $requirements->asksPassword),
            EncryptionKeySetupRequirement::GenerateNew => self::describePageTasks('generates the encryption key', $requirements->asksPassword),
            EncryptionKeySetupRequirement::AskExisting => self::describePageTasks('asks the encryption key the stored data was encrypted with', $requirements->asksPassword),
            EncryptionKeySetupRequirement::UnusableKeyFile => sprintf(
                'The key file "%s" of the data directory exists but holds no usable key, and the setup page never replaces it: fix the file or remove it, then open the address.',
                GeolocEncryptionKeySource::KEY_FILE_NAME,
            ),
        };
    }

    private static function describePageTasks(?string $encryptionKeyTask, bool $asksPassword): string
    {
        $pageTasks = [];
        if (null !== $encryptionKeyTask) {
            $pageTasks[] = $encryptionKeyTask;
        }

        if ($asksPassword) {
            $pageTasks[] = 'asks the administrator password';
        }

        return sprintf('Open it in a browser: the setup page %s.', implode(' and ', $pageTasks));
    }

    private function readServerName(): string
    {
        $serverName = getenv('SERVER_NAME');

        return false === $serverName ? '' : $serverName;
    }
}
