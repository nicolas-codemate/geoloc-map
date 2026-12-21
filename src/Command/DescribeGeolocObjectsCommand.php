<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\DatabaseConfigurationState;
use App\Enum\GeolocObjectsImportProposalStatus;
use App\Exception\UnreadableDatabaseException;
use App\Model\MapConfigurationImportAnalysisResult;
use App\Service\ConfiguredStorageMode;
use App\Service\DatabaseConfigurationStateResolver;
use App\Service\GeolocObjectsImportProposalReader;
use Closure;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Run by the web container at each start. It never imports: the maps of GEOLOC_OBJECTS are imported from /admin or with app:configuration:import.
 */
#[AsCommand(name: 'app:configuration:describe-geoloc-objects', description: 'Prints whether the maps of GEOLOC_OBJECTS wait for their import into the empty configuration database')]
final readonly class DescribeGeolocObjectsCommand
{
    private const string SET_THE_PASSWORD_THROUGH_THE_SETUP_ADDRESS = 'set an administrator password through the setup address';

    private const string SET_THE_PASSWORD_HASH_VARIABLE = 'set ADMIN_PASSWORD_HASH';

    /**
     * @param Closure(): DatabaseConfigurationStateResolver $databaseConfigurationStateResolverProvider
     * @param Closure(): GeolocObjectsImportProposalReader  $geolocObjectsImportProposalReaderProvider
     */
    public function __construct(
        private ConfiguredStorageMode $configuredStorageMode,
        #[AutowireServiceClosure(DatabaseConfigurationStateResolver::class)]
        private Closure $databaseConfigurationStateResolverProvider,
        #[AutowireServiceClosure(GeolocObjectsImportProposalReader::class)]
        private Closure $geolocObjectsImportProposalReaderProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $configurationStorageMode = $this->configuredStorageMode->resolve();
        if (!$configurationStorageMode->storesConfigurationInDatabase()) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.');

            return Command::FAILURE;
        }

        try {
            return match (($this->databaseConfigurationStateResolverProvider)()->resolve()) {
                DatabaseConfigurationState::Configured => $this->describeGeolocObjects($io, howToEnableTheAdministration: null),
                DatabaseConfigurationState::PasswordHashMissingWithKeyVariable => $this->describeGeolocObjects($io, self::SET_THE_PASSWORD_HASH_VARIABLE),
                DatabaseConfigurationState::PasswordHashMissingWithKeyFile => $this->describeGeolocObjects($io, self::SET_THE_PASSWORD_THROUGH_THE_SETUP_ADDRESS),
                DatabaseConfigurationState::EncryptionKeyMissing,
                DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing => $this->skipWithoutEncryptionKey($io),
            };
        } catch (UnreadableDatabaseException|DatabaseException) {
            $io->writeln('GEOLOC_OBJECTS not checked: the base cannot be read.');

            return Command::FAILURE;
        }
    }

    private function skipWithoutEncryptionKey(SymfonyStyle $io): int
    {
        $io->writeln('GEOLOC_OBJECTS not checked: it is checked at the first start with a usable encryption key.');

        return Command::SUCCESS;
    }

    /**
     * @param ?string $howToEnableTheAdministration null when the administration is enabled
     */
    private function describeGeolocObjects(SymfonyStyle $io, ?string $howToEnableTheAdministration): int
    {
        $geolocObjectsImportProposalReader = ($this->geolocObjectsImportProposalReaderProvider)();
        $proposal = $geolocObjectsImportProposalReader->read();

        $proposalLine = match ($proposal->status) {
            GeolocObjectsImportProposalStatus::BaseHoldsMaps => 'GEOLOC_OBJECTS is ignored: the database already holds maps.',
            GeolocObjectsImportProposalStatus::NothingToImport => 'GEOLOC_OBJECTS holds no map to import.',
            GeolocObjectsImportProposalStatus::Unreadable => 'GEOLOC_OBJECTS cannot be read, so its maps cannot be imported. The error is logged.',
            GeolocObjectsImportProposalStatus::NoImportableMap => 'GEOLOC_OBJECTS holds no map that can be imported: the json mode served none of them.',
            GeolocObjectsImportProposalStatus::Importable => self::describeWaitingMaps(
                $proposal->getAnalysisResult(),
                $howToEnableTheAdministration,
                $geolocObjectsImportProposalReader,
            ),
        };
        $io->writeln($proposalLine, OutputInterface::OUTPUT_RAW);

        // Unreadable included: it must not stop the container, the base stays empty and /admin names the likely causes.
        return Command::SUCCESS;
    }

    /**
     * Some warnings, such as an unknown key, are warnings of app:configuration:import too: only its errors make it refuse the file.
     */
    private static function describeWaitingMaps(
        MapConfigurationImportAnalysisResult $analysisResult,
        ?string $howToEnableTheAdministration,
        GeolocObjectsImportProposalReader $geolocObjectsImportProposalReader,
    ): string {
        $waitingMapsSummary = sprintf(
            'GEOLOC_OBJECTS holds %d map(s) waiting for their import, with %d warning(s)',
            count($analysisResult->normalizedMapConfigurations),
            count($analysisResult->warnings),
        );

        if (null === $howToEnableTheAdministration) {
            return $waitingMapsSummary . ': log in to /admin to preview and import them.';
        }

        if ($geolocObjectsImportProposalReader->isAcceptedByStrictImport()) {
            return sprintf('%s: import them with app:configuration:import <file>, or %s to preview and import them in /admin.', $waitingMapsSummary, $howToEnableTheAdministration);
        }

        return sprintf('%s. app:configuration:import <file> refuses the values the json mode replaced, dropped or kept: %s to import the maps in /admin as the json mode served them.', $waitingMapsSummary, $howToEnableTheAdministration);
    }
}
