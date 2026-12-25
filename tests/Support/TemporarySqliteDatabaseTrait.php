<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\AdministratorPassword;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\GeolocEncryptionKeySource;
use App\Service\MapDefinitionConverter;
use App\Service\OwnerOnlyFileWriter;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\ParameterType;
use Doctrine\Migrations\Event\MigrationsEventArgs;
use Doctrine\Migrations\Events;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events as OrmEvents;
use PDOException;
use PHPUnit\Framework\Attributes\After;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Points GEOLOC_DATA_DIR to a fresh directory for one test. Call it before booting the kernel. It also gives getService().
 */
trait TemporarySqliteDatabaseTrait
{
    use TypedServiceTrait;

    private const array OVERRIDDEN_ENVIRONMENT_VARIABLES = ['GEOLOC_DATA_DIR', 'GEOLOC_CONFIG_STORAGE', 'GEOLOC_OBJECTS', 'GEOLOC_ENCRYPTION_KEY', 'GEOLOC_BACKUP_RETENTION_COUNT', 'GEOLOC_BACKUP_SCHEDULE', 'GEOLOC_BACKUP_DESTINATIONS', 'GEOLOC_BACKUP_EMAIL_RECIPIENTS', 'GEOLOC_BACKUP_EMAIL_SENDER', 'MAILER_DSN', 'SERVER_NAME', 'ADMIN_PASSWORD_HASH', 'TRUSTED_PROXIES', 'SYMFONY_TRUSTED_PROXIES'];

    private const string LAST_MIGRATION_WITH_CLOSURE_COLUMNS = 'App\Migrations\Version20261213170000';

    private const string ADMIN_PASSWORD = 'correct horse battery staple';

    private const array CONFIGURATION_TABLE_NAMES = ['map_definition', 'time_rule_definition', 'geolocated_object_definition'];

    private ?string $temporarySqliteDirectory = null;

    /** @var array<string>|null */
    private ?array $trustedProxiesBeforeTemporaryDatabase = null;

    /** @var int<0, 63> */
    private int $trustedHeaderSetBeforeTemporaryDatabase = 0;

    /** @var array<string, array{env: mixed, server: mixed, process: string|false}> */
    private array $environmentValuesBeforeTemporaryDatabase = [];

    protected function useTemporarySqliteDatabase(string $configurationStorageMode = 'json'): string
    {
        $temporarySqliteDirectory = sys_get_temp_dir() . '/geoloc_map_test_' . uniqid();
        mkdir($temporarySqliteDirectory);
        $this->temporarySqliteDirectory = $temporarySqliteDirectory;

        $this->trustedProxiesBeforeTemporaryDatabase = Request::getTrustedProxies();
        /** @var int<0, 63> $trustedHeaderSet */
        $trustedHeaderSet = Request::getTrustedHeaderSet();
        $this->trustedHeaderSetBeforeTemporaryDatabase = $trustedHeaderSet;

        foreach (self::OVERRIDDEN_ENVIRONMENT_VARIABLES as $variableName) {
            $this->environmentValuesBeforeTemporaryDatabase[$variableName] = [
                'env' => $_ENV[$variableName] ?? null,
                'server' => $_SERVER[$variableName] ?? null,
                'process' => getenv($variableName),
            ];
        }

        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $temporarySqliteDirectory);
        $this->setTestEnvironmentVariable('GEOLOC_CONFIG_STORAGE', $configurationStorageMode);

        return $temporarySqliteDirectory;
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceGeolocObjectsEnvironmentValue(string $geolocObjectsValue): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_OBJECTS', $geolocObjectsValue);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function removeGeolocObjectsEnvironmentValue(): void
    {
        $this->removeTestEnvironmentVariable('GEOLOC_OBJECTS');
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceEncryptionKeyEnvironmentValue(string $encryptionKey): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_ENCRYPTION_KEY', $encryptionKey);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceBackupRetentionCountEnvironmentValue(string $value): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_BACKUP_RETENTION_COUNT', $value);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceBackupScheduleEnvironmentValue(string $value): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_BACKUP_SCHEDULE', $value);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceBackupDestinationsEnvironmentValue(string $value): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_BACKUP_DESTINATIONS', $value);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceBackupEmailRecipientsEnvironmentValue(string $value): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_BACKUP_EMAIL_RECIPIENTS', $value);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceBackupEmailSenderEnvironmentValue(string $value): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_BACKUP_EMAIL_SENDER', $value);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceMailerDsnEnvironmentValue(string $value): void
    {
        $this->setTestEnvironmentVariable('MAILER_DSN', $value);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceServerNameEnvironmentValue(string $value): void
    {
        $this->setTestEnvironmentVariable('SERVER_NAME', $value);
        putenv('SERVER_NAME=' . $value);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceAdminPasswordHashEnvironmentValue(string $adminPasswordHash): void
    {
        $this->setTestEnvironmentVariable('ADMIN_PASSWORD_HASH', $adminPasswordHash);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceTrustedProxiesEnvironmentValue(string $trustedProxies): void
    {
        $this->setTestEnvironmentVariable('TRUSTED_PROXIES', $trustedProxies);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function replaceSymfonyTrustedProxiesEnvironmentValue(string $symfonyTrustedProxies): void
    {
        $this->setTestEnvironmentVariable('SYMFONY_TRUSTED_PROXIES', $symfonyTrustedProxies);
    }

    /**
     * Takes effect on the next kernel boot. Call it after useTemporarySqliteDatabase(), which restores the previous value.
     */
    protected function removeEncryptionKeyEnvironmentValue(): void
    {
        $this->removeTestEnvironmentVariable('GEOLOC_ENCRYPTION_KEY');
    }

    /**
     * A null key means the variable is not set at all.
     */
    protected function useEncryptionKey(?string $encryptionKey): void
    {
        if (null === $encryptionKey) {
            $this->removeEncryptionKeyEnvironmentValue();

            return;
        }

        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
    }

    /**
     * Writes the key file of the temporary data directory, readable by its owner only, and returns its path.
     */
    protected function writeEncryptionKeyFile(string $keyFileContents): string
    {
        $keyFilePath = $this->getEncryptionKeyFilePath();
        (new OwnerOnlyFileWriter(new Filesystem()))->write($keyFilePath, $keyFileContents);

        return $keyFilePath;
    }

    protected function removeEncryptionKeyFile(): void
    {
        (new Filesystem())->remove($this->getEncryptionKeyFilePath());
    }

    protected function getEncryptionKeyFilePath(): string
    {
        return $this->getTemporarySqliteDirectory() . '/' . GeolocEncryptionKeySource::KEY_FILE_NAME;
    }

    /**
     * Call it once the schema is created.
     */
    protected function storeAdministratorPasswordHash(string $passwordHash): void
    {
        $this->getDatabaseConnection()->executeStatement(
            sprintf('INSERT OR REPLACE INTO %s (id, password_hash) VALUES (?, ?)', AdministratorPassword::TABLE_NAME),
            [AdministratorPassword::SINGLE_ROW_ID, $passwordHash],
        );
    }

    protected static function hashAdminPassword(): string
    {
        return password_hash(self::ADMIN_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    protected function useDatabaseMode(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
    }

    protected function createDatabaseSchema(KernelInterface $kernel): void
    {
        $this->migrateDatabaseSuccessfully($kernel);
    }

    protected function migrateDatabaseSuccessfully(KernelInterface $kernel, string $targetVersion = 'latest', bool $dryRun = false): void
    {
        $migrationOutput = new BufferedOutput();
        $exitCode = $this->runDoctrineMigrations($kernel, $targetVersion, $dryRun, $migrationOutput);

        $this->assertSame(0, $exitCode, $migrationOutput->fetch());
    }

    protected function runDoctrineMigrations(KernelInterface $kernel, string $targetVersion = 'latest', bool $dryRun = false, ?OutputInterface $output = null): int
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        return $application->run(
            new ArrayInput(['command' => 'doctrine:migrations:migrate', 'version' => $targetVersion, '--no-interaction' => true, '--all-or-nothing' => null, '--dry-run' => $dryRun]),
            $output ?? new BufferedOutput(),
        );
    }

    /**
     * @return list<string>
     */
    protected function findBackupFileNames(): array
    {
        $backupFilePaths = glob($this->getTemporarySqliteDirectory() . '/backups/*.json.enc');
        $this->assertIsArray($backupFilePaths);

        return array_map(basename(...), $backupFilePaths);
    }

    protected function getBackupFilePath(string $backupId): string
    {
        return $this->getTemporarySqliteDirectory() . '/backups/' . $backupId . '.json.enc';
    }

    /**
     * The listener runs inside the transaction of the migrations, once every migration has run.
     *
     * @param Closure(MigrationsEventArgs): void $listener
     */
    protected function listenToMigrationsMigrated(Closure $listener): void
    {
        static::getContainer()->get(EntityManagerInterface::class)->getEventManager()->addEventListener(
            Events::onMigrationsMigrated,
            new class ($listener) {
                /**
                 * @param Closure(MigrationsEventArgs): void $listener
                 */
                public function __construct(private readonly Closure $listener)
                {
                }

                public function onMigrationsMigrated(MigrationsEventArgs $eventArgs): void
                {
                    ($this->listener)($eventArgs);
                }
            },
        );
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    protected function storeMapConfigurations(array $pivotMapConfigurations): void
    {
        $container = static::getContainer();
        $mapDefinitionConverter = $container->get(MapDefinitionConverter::class);
        $entityManager = $container->get(EntityManagerInterface::class);

        $createdAt = new DateTimeImmutable('2026-12-06 10:00:00');
        foreach ($pivotMapConfigurations as $pivotMapConfiguration) {
            $entityManager->persist($mapDefinitionConverter->toMapDefinition(PivotMapConfigurationCompleter::completeMapForStorage($pivotMapConfiguration), $createdAt));
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    protected function closeStoredMapManually(string $mapName, DateTimeImmutable $closedAt, ?DateTimeImmutable $reopensAt): void
    {
        $container = static::getContainer();
        $this->assertNotNull($container->get(MapDefinitionRepository::class)->findOneBy(['name' => $mapName]));

        $container->get(MapManualClosureRepository::class)->storeManualClosureOfExistingMap($mapName, $closedAt, $reopensAt);
        $container->get(EntityManagerInterface::class)->clear();
    }

    protected function storeLeftoverManualClosure(string $mapName, string $startedAtUtc = '2025-06-01 08:00:00'): void
    {
        $this->getDatabaseConnection()->executeStatement(
            'INSERT INTO map_manual_closure (map_name, started_at, reopens_at) VALUES (?, ?, NULL)',
            [$mapName, $startedAtUtc],
        );
    }

    protected function insertMapWithClosure(int $mapId, string $mapName, string $startedAtSqlLiteral, string $reopensAtSqlLiteral): void
    {
        $this->getDatabaseConnection()->executeStatement(sprintf(
            "INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, manual_closure_started_at, manual_closure_reopens_at) VALUES (%d, '%s', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00', %s, %s)",
            $mapId,
            $mapName,
            $startedAtSqlLiteral,
            $reopensAtSqlLiteral,
        ));
    }

    protected function reopenStoredMap(string $mapName): void
    {
        $container = static::getContainer();
        $this->assertNotNull($container->get(MapDefinitionRepository::class)->findOneBy(['name' => $mapName]));

        $container->get(MapManualClosureRepository::class)->deleteManualClosureOfMap($mapName);
        $container->get(EntityManagerInterface::class)->clear();
    }

    protected function makeEveryFlushFailWithALostConnection(string $driverMessage = 'Simulated lost connection'): void
    {
        $this->getService(EntityManagerInterface::class)->getEventManager()->addEventListener(
            OrmEvents::onFlush,
            new class ($driverMessage) {
                public function __construct(private readonly string $driverMessage)
                {
                }

                public function onFlush(): void
                {
                    throw new ConnectionException(PdoDriverException::new(new PDOException($this->driverMessage)), null);
                }
            },
        );
    }

    protected function getDatabaseConnection(): Connection
    {
        return $this->getService(Connection::class, 'doctrine.dbal.default_connection');
    }

    protected function getTemporarySqliteDirectory(): string
    {
        $this->assertNotNull($this->temporarySqliteDirectory);

        return $this->temporarySqliteDirectory;
    }

    protected function fetchMapId(string $mapName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', [$mapName]);
    }

    protected function fetchObjectId(string $objectName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [$objectName]);
    }

    /**
     * @return list<array{string, int}>
     */
    protected function fetchStoredNamesAndPositions(): array
    {
        $rows = $this->getDatabaseConnection()->fetchAllNumeric('SELECT name, position FROM geolocated_object_definition ORDER BY position');

        return array_map(static fn (array $row): array => [(string) $row[0], (int) $row[1]], $rows);
    }

    protected function fetchSourceRevision(string $mapName, string $geolocatedObjectName): string
    {
        $sourceRevision = $this->getDatabaseConnection()->fetchOne(
            'SELECT geolocated_object.source_revision FROM geolocated_object_definition geolocated_object INNER JOIN map_definition ON map_definition.id = geolocated_object.map_definition_id WHERE map_definition.name = ? AND geolocated_object.name = ?',
            [$mapName, $geolocatedObjectName],
        );
        $this->assertIsString($sourceRevision);

        return $sourceRevision;
    }

    protected function alterStoredQueryParameters(string $geolocatedObjectName): void
    {
        $connection = $this->getDatabaseConnection();
        $rawQueryParameters = $connection->fetchOne(
            'SELECT query_parameters FROM geolocated_object_definition WHERE name = ?',
            [$geolocatedObjectName],
        );
        $this->assertIsString($rawQueryParameters);

        $lastByteFlipped = chr(ord($rawQueryParameters[-1]) ^ 0x01);
        $alteredQueryParameters = substr($rawQueryParameters, 0, -1) . $lastByteFlipped;
        $connection->executeStatement(
            'UPDATE geolocated_object_definition SET query_parameters = ? WHERE name = ?',
            [$alteredQueryParameters, $geolocatedObjectName],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    protected function countRows(string $tableName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT COUNT(*) FROM ' . $tableName);
    }

    /**
     * @return array<string, int>
     */
    protected function countConfigurationRows(): array
    {
        $rowCountsByTableName = [];
        foreach (self::CONFIGURATION_TABLE_NAMES as $tableName) {
            $rowCountsByTableName[$tableName] = $this->countRows($tableName);
        }

        return $rowCountsByTableName;
    }

    /**
     * @param 'id'|'name' $orderByColumn id gives the order the maps were stored in
     *
     * @return list<string>
     */
    protected function fetchStoredMapNamesOrderedBy(string $orderByColumn): array
    {
        $storedMapNames = $this->getDatabaseConnection()->fetchFirstColumn('SELECT name FROM map_definition ORDER BY ' . $orderByColumn);

        return array_map(static fn(mixed $storedMapName): string => (string) $storedMapName, $storedMapNames);
    }

    protected function computeStoredConfigurationFingerprint(): string
    {
        return $this->getService(MapDefinitionRepository::class)->computeConfigurationFingerprint();
    }

    protected function readProjectFile(string $projectFileRelativePath): string
    {
        $projectFileContents = file_get_contents(dirname(__DIR__, 2) . '/' . $projectFileRelativePath);
        $this->assertIsString($projectFileContents);

        return $projectFileContents;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function readProjectJsonFile(string $projectFileRelativePath): array
    {
        return json_decode($this->readProjectFile($projectFileRelativePath), true, flags: JSON_THROW_ON_ERROR);
    }

    protected function fetchPragma(string $pragmaName): string
    {
        $pragmaValue = $this->getDatabaseConnection()->fetchOne('PRAGMA ' . $pragmaName);
        $this->assertIsScalar($pragmaValue);

        return (string) $pragmaValue;
    }

    /**
     * The negative priority runs it after tearDown(), which stops the kernel that uses the database.
     */
    #[After(priority: -10)]
    protected function removeTemporarySqliteDatabase(): void
    {
        foreach ($this->environmentValuesBeforeTemporaryDatabase as $variableName => $previousValues) {
            $this->restoreEnvironmentValue($_ENV, $variableName, $previousValues['env']);
            $this->restoreEnvironmentValue($_SERVER, $variableName, $previousValues['server']);
            putenv(false === $previousValues['process'] ? $variableName : $variableName . '=' . $previousValues['process']);
        }
        $this->environmentValuesBeforeTemporaryDatabase = [];

        if (null !== $this->trustedProxiesBeforeTemporaryDatabase) {
            Request::setTrustedProxies($this->trustedProxiesBeforeTemporaryDatabase, $this->trustedHeaderSetBeforeTemporaryDatabase);
            $this->trustedProxiesBeforeTemporaryDatabase = null;
        }

        if (null === $this->temporarySqliteDirectory) {
            return;
        }

        (new Filesystem())->remove($this->temporarySqliteDirectory);
        $this->temporarySqliteDirectory = null;
    }

    private function setTestEnvironmentVariable(string $variableName, string $value): void
    {
        $_ENV[$variableName] = $value;
        $_SERVER[$variableName] = $value;
    }

    private function removeTestEnvironmentVariable(string $variableName): void
    {
        unset($_ENV[$variableName], $_SERVER[$variableName]);
        putenv($variableName);
    }

    /**
     * @param array<string, mixed> $environment
     */
    private function restoreEnvironmentValue(array &$environment, string $variableName, mixed $previousValue): void
    {
        if (null === $previousValue) {
            unset($environment[$variableName]);

            return;
        }

        $environment[$variableName] = $previousValue;
    }
}
