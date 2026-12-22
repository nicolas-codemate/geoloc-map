<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ExecutionResult;

class DescribeGeolocObjectsCommandTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string DEVIATION_FIXTURE_PATH = './tests/Fixtures/geoloc_objects_with_deviations.json';

    private const string ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string MAP_WITHOUT_DEVIATION = '[{"mapName": "fleet", "objects": [{"name": "Van", "enable_sandbox": true}]}]';

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testWaitingMapsWithAPasswordHashPointToTheAdministration(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(
            "GEOLOC_OBJECTS holds 3 map(s) waiting for their import, with 15 warning(s): log in to /admin to preview and import them.\n",
            $executionResult->getOutput(),
        );
        $this->assertNothingWasWritten();
    }

    public function testWaitingMapsWithDeviationsAndAKeyVariableWithoutPasswordHashSayTheStrictImportRefusesThem(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(
            'GEOLOC_OBJECTS holds 3 map(s) waiting for their import, with 15 warning(s). app:configuration:import <file> refuses the values the json mode replaced, dropped or kept:'
            . " set ADMIN_PASSWORD_HASH to import the maps in /admin as the json mode served them.\n",
            $executionResult->getOutput(),
        );
        $this->assertNothingWasWritten();
    }

    public function testWaitingMapsWithoutDeviationAndAKeyVariableWithoutPasswordHashOfferBothImports(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::MAP_WITHOUT_DEVIATION);
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(
            'GEOLOC_OBJECTS holds 1 map(s) waiting for their import, with 0 warning(s): import them with app:configuration:import <file>,'
            . " or set ADMIN_PASSWORD_HASH to preview and import them in /admin.\n",
            $executionResult->getOutput(),
        );
        $this->assertNothingWasWritten();
    }

    public function testWaitingMapsWithAKeyFileWithoutPasswordHashPointToTheSetupAddress(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::MAP_WITHOUT_DEVIATION);
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::ENCRYPTION_KEY . "\n");
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(
            'GEOLOC_OBJECTS holds 1 map(s) waiting for their import, with 0 warning(s): import them with app:configuration:import <file>,'
            . " or set an administrator password through the setup address to preview and import them in /admin.\n",
            $executionResult->getOutput(),
        );
        $this->assertNothingWasWritten();
    }

    public function testWaitingMapsWithDeviationsAndAKeyFileWithoutPasswordHashPointToTheSetupAddress(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::ENCRYPTION_KEY . "\n");
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(
            'GEOLOC_OBJECTS holds 3 map(s) waiting for their import, with 15 warning(s). app:configuration:import <file> refuses the values the json mode replaced, dropped or kept:'
            . " set an administrator password through the setup address to import the maps in /admin as the json mode served them.\n",
            $executionResult->getOutput(),
        );
        $this->assertNothingWasWritten();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function warningTheStrictImportAlsoGivesProvider(): iterable
    {
        yield 'unknown key of a map' => ['[{"mapName": "fleet", "comment": "north depot", "objects": [{"name": "Van", "enable_sandbox": true}]}]'];
        yield 'unknown key of an object' => ['[{"mapName": "fleet", "objects": [{"name": "Van", "enable_sandbox": true, "comment": "north depot"}]}]'];
        yield 'startTime and endTime next to timeSlots' => ['[{"mapName": "fleet", "time_ranges": [{"days": ["Monday"], "startTime": "08:00", "endTime": "18:00", "timeSlots": [{"startTime": "09:00", "endTime": "12:00"}]}], "objects": [{"name": "Van", "enable_sandbox": true}]}]'];
        yield 'endTime on an open rule' => ['[{"mapName": "fleet", "time_ranges": [{"days": ["Monday"], "startTime": "open", "endTime": "18:00"}], "objects": [{"name": "Van", "enable_sandbox": true}]}]'];
        yield 'legacy start and end keys' => ['[{"mapName": "fleet", "time_ranges": [{"days": ["Monday"], "start": "08:00", "end": "18:00"}], "objects": [{"name": "Van", "enable_sandbox": true}]}]'];
    }

    #[DataProvider('warningTheStrictImportAlsoGivesProvider')]
    public function testWaitingMapsWhoseWarningsTheStrictImportAcceptsOfferBothImports(string $geolocObjectsValue): void
    {
        $this->replaceGeolocObjectsEnvironmentValue($geolocObjectsValue);
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(
            'GEOLOC_OBJECTS holds 1 map(s) waiting for their import, with 1 warning(s): import them with app:configuration:import <file>,'
            . " or set ADMIN_PASSWORD_HASH to preview and import them in /admin.\n",
            $executionResult->getOutput(),
        );
        $this->assertNothingWasWritten();
    }

    public function testStoredPasswordHashCountsAsRecognized(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::MAP_WITHOUT_DEVIATION);
        $this->bootKernelWithEmptyDatabase();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringEndsWith(": log in to /admin to preview and import them.\n", $executionResult->getOutput());
    }

    public function testBaseHoldingMapsIgnoresGeolocObjects(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();
        $this->storeMapConfigurations([['mapName' => 'map_already_stored']]);

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame("GEOLOC_OBJECTS is ignored: the database already holds maps.\n", $executionResult->getOutput());
        $this->assertSame(['map_already_stored'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->findBackupFileNames());
    }

    public function testEmptyGeolocObjectsHasNothingToImport(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('');
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame("GEOLOC_OBJECTS holds no map to import.\n", $executionResult->getOutput());
    }

    public function testUnreadableGeolocObjectsSucceedsWithoutTheErrorMessage(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('[{"mapName": ');
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame("GEOLOC_OBJECTS cannot be read, so its maps cannot be imported. The error is logged.\n", $executionResult->getOutput());
        $this->assertNothingWasWritten();
    }

    public function testGeolocObjectsWithoutAnyServedMapHasNoImportableMap(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('["x", {"mapName": "admin"}]');
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame("GEOLOC_OBJECTS holds no map that can be imported: the json mode served none of them.\n", $executionResult->getOutput());
        $this->assertNothingWasWritten();
    }

    public function testWithoutEncryptionKeyGeolocObjectsIsNotChecked(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->removeEncryptionKeyEnvironmentValue();
        $this->bootKernelWithEmptyDatabase();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame("GEOLOC_OBJECTS not checked: it is checked at the first start with a usable encryption key.\n", $executionResult->getOutput());
        $this->assertNothingWasWritten();
    }

    public function testJsonModeIsRefusedWithoutCreatingTheDataDirectory(): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_CONFIG_STORAGE', 'json');
        rmdir($this->dataDirectory);
        self::bootKernel();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.',
            preg_replace('/\s+/', ' ', $executionResult->getDisplay()) ?? '',
        );
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    public function testUnreadableBaseFailsOnTheErrorOutput(): void
    {
        file_put_contents($this->dataDirectory . '/geoloc-map.sqlite', 'not a SQLite base');
        self::bootKernel();

        $executionResult = $this->runDescribeCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame("GEOLOC_OBJECTS not checked: the base cannot be read.\n", $executionResult->getErrorOutput());
    }

    private function bootKernelWithEmptyDatabase(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
    }

    private function runDescribeCommand(): ExecutionResult
    {
        return self::runCommand('app:configuration:describe-geoloc-objects');
    }

    private function assertNothingWasWritten(): void
    {
        $this->assertSame([], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame(['map_definition' => 0, 'time_rule_definition' => 0, 'geolocated_object_definition' => 0], $this->countConfigurationRows());
        $this->assertSame([], $this->findBackupFileNames());
    }
}
