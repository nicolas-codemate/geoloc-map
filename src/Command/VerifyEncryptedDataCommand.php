<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ConfigurationStorageMode;
use App\Enum\EncryptionKeyOrigin;
use App\Exception\InvalidConfigurationStorageModeException;
use App\Exception\InvalidEncryptionKeyException;
use App\Exception\UnreadableEncryptedFileException;
use App\Repository\MapDefinitionRepository;
use App\Security\ThrowableLogDescriber;
use App\Service\ConfiguredStorageMode;
use App\Service\FileEncrypter;
use App\Service\GeolocatedObjectDefinitionLoader;
use App\Service\GeolocEncryptionKeyChecker;
use App\Service\GeolocEncryptionKeySource;
use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Run it before and after every upgrade of the KeyManagement packages: the component gives no compatibility promise
 * on the stored format.
 */
#[AsCommand(name: 'app:encryption:verify', description: 'Decrypts every stored value and the given encrypted files, and lists the unreadable ones')]
final readonly class VerifyEncryptedDataCommand
{
    /**
     * @param Closure(): GeolocEncryptionKeyChecker       $geolocEncryptionKeyCheckerProvider
     * @param Closure(): GeolocEncryptionKeySource        $geolocEncryptionKeySourceProvider
     * @param Closure(): MapDefinitionRepository          $mapDefinitionRepositoryProvider
     * @param Closure(): GeolocatedObjectDefinitionLoader $geolocatedObjectDefinitionLoaderProvider
     * @param Closure(): FileEncrypter                    $fileEncrypterProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(GeolocEncryptionKeyChecker::class)]
        private Closure $geolocEncryptionKeyCheckerProvider,
        #[AutowireServiceClosure(GeolocEncryptionKeySource::class)]
        private Closure $geolocEncryptionKeySourceProvider,
        #[AutowireServiceClosure(MapDefinitionRepository::class)]
        private Closure $mapDefinitionRepositoryProvider,
        #[AutowireServiceClosure(GeolocatedObjectDefinitionLoader::class)]
        private Closure $geolocatedObjectDefinitionLoaderProvider,
        #[AutowireServiceClosure(FileEncrypter::class)]
        private Closure $fileEncrypterProvider,
    ) {
    }

    /**
     * @param list<string> $encryptedFilePaths
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Paths of encrypted files to check, such as backups')]
        array $encryptedFilePaths = [],
    ): int {
        try {
            $configurationStorageMode = $this->configuredStorageMode->resolve();
        } catch (InvalidConfigurationStorageModeException $invalidConfigurationStorageModeException) {
            CommandOutput::writeErrorLine($io, $invalidConfigurationStorageModeException->getMessage());

            return Command::FAILURE;
        }

        $encryptionKeyIsNeeded = match ($configurationStorageMode) {
            ConfigurationStorageMode::Json => [] !== $encryptedFilePaths,
            ConfigurationStorageMode::Database => true,
        };

        if ($encryptionKeyIsNeeded) {
            try {
                ($this->geolocEncryptionKeyCheckerProvider)()->assertKeyIsValid();
            } catch (InvalidEncryptionKeyException $invalidEncryptionKeyException) {
                CommandOutput::writeErrorLine($io, $invalidEncryptionKeyException->getMessage());

                return Command::FAILURE;
            }
        }

        $errorIo = $io->getErrorStyle();

        try {
            [$checkedGeolocatedObjectCount, $unreadableValueLines] = match ($configurationStorageMode) {
                // json mode is not refused here, unlike the other database commands: its encrypted files are still checked below.
                ConfigurationStorageMode::Json => $this->noteThatJsonModeStoresNoValue($io),
                ConfigurationStorageMode::Database => $this->checkStoredGeolocatedObjects(),
            };
        } catch (DatabaseException $databaseException) {
            CommandOutput::writeErrorLine($io, sprintf('Check stopped: the base cannot be read (%s).', ThrowableLogDescriber::describe($databaseException)));

            return Command::FAILURE;
        }

        foreach ($encryptedFilePaths as $encryptedFilePath) {
            $unreadableFileLine = $this->checkEncryptedFile($encryptedFilePath);
            if (null !== $unreadableFileLine) {
                $unreadableValueLines[] = $unreadableFileLine;
            }
        }

        $checkedSummary = sprintf(
            'Checked %d stored geolocated object(s) and %d file(s).',
            $checkedGeolocatedObjectCount,
            count($encryptedFilePaths),
        );

        if ([] === $unreadableValueLines) {
            $io->success($checkedSummary . ' Every value is readable.');

            return Command::SUCCESS;
        }

        CommandOutput::writeListing($errorIo, $unreadableValueLines);
        CommandOutput::writeErrorBlock($errorIo, sprintf(
            '%s %d cannot be read. Check %s.',
            $checkedSummary,
            count($unreadableValueLines),
            $this->describeEncryptionKeyInUse(),
        ));

        return Command::FAILURE;
    }

    /**
     * @return array{int, list<string>} the number of checked objects and one line per unreadable object
     */
    private function noteThatJsonModeStoresNoValue(SymfonyStyle $io): array
    {
        $io->note('json mode: no database to check.');

        return [0, []];
    }

    /**
     * @return array{int, list<string>} the number of checked objects and one line per unreadable object
     *
     * @throws DatabaseException
     */
    private function checkStoredGeolocatedObjects(): array
    {
        $checkedGeolocatedObjectCount = 0;
        $unreadableValueLines = [];

        foreach (($this->mapDefinitionRepositoryProvider)()->findAllWithTimeRules() as $mapDefinition) {
            $geolocatedObjectsLoadResult = ($this->geolocatedObjectDefinitionLoaderProvider)()->loadGeolocatedObjectsOfMap($mapDefinition);

            $checkedGeolocatedObjectCount += count($geolocatedObjectsLoadResult->readableGeolocatedObjects);
            $checkedGeolocatedObjectCount += count($geolocatedObjectsLoadResult->unreadableGeolocatedObjects);

            foreach ($geolocatedObjectsLoadResult->unreadableGeolocatedObjects as $unreadableGeolocatedObject) {
                $unreadableValueLines[] = sprintf(
                    'Map "%s": object "%s" (position %d) cannot be decrypted: %s',
                    $mapDefinition->getName(),
                    $unreadableGeolocatedObject->name,
                    $unreadableGeolocatedObject->position,
                    $unreadableGeolocatedObject->failureReason,
                );
            }
        }

        return [$checkedGeolocatedObjectCount, $unreadableValueLines];
    }

    /**
     * Only called after a value failed to decrypt, so the key was found and checked before.
     */
    private function describeEncryptionKeyInUse(): string
    {
        $geolocEncryptionKeySource = ($this->geolocEncryptionKeySourceProvider)();

        return match ($geolocEncryptionKeySource->find()?->origin) {
            EncryptionKeyOrigin::EnvironmentVariable, null => 'GEOLOC_ENCRYPTION_KEY',
            EncryptionKeyOrigin::DataDirectoryFile => sprintf('the key file "%s"', $geolocEncryptionKeySource->keyFilePath()),
        };
    }

    private function checkEncryptedFile(string $encryptedFilePath): ?string
    {
        try {
            ($this->fileEncrypterProvider)()->decryptFileContents($encryptedFilePath);
        } catch (UnreadableEncryptedFileException $unreadableEncryptedFileException) {
            return $unreadableEncryptedFileException->getMessage();
        }

        return null;
    }
}
