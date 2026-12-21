<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\AdministrationSetupTestTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ExecutionResult;
use Symfony\Component\Process\Process;

class PrepareSetupAddressCommandTest extends KernelTestCase
{
    use AdministrationSetupTestTrait;
    use TemporarySqliteDatabaseTrait;

    private const string ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string TOKEN_PATTERN = '~/admin/setup\?token=(?<token>[A-Za-z0-9_-]{43})\n~';

    private string $dataDirectory;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testNotConfiguredPrintsTheAddressAndStoresOnlyTheHashOfTheToken(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com:443, php:80');
        $this->bootWithoutKeyOnMigratedBase();

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $token = $this->extractToken($executionResult);
        $this->assertSame(
            "Setup address, valid until the next start: https://carte.example.com/admin/setup?token={$token}\n"
            . "Open it in a browser: the setup page generates the encryption key and asks the administrator password.\n",
            $executionResult->getOutput(),
        );
        $this->assertSame('', $executionResult->getErrorOutput());
        $tokenHashFilePath = $this->getSetupTokenHashFilePath();
        $this->assertSame(hash('sha256', $token), file_get_contents($tokenHashFilePath));
        $this->assertSame(0o600, fileperms($tokenHashFilePath) & 0o777);
        $this->assertTrue($this->getAdministrationSetupToken()->isValid($token));
    }

    public function testSecondRunInvalidatesTheFirstToken(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com');
        $this->bootWithoutKeyOnMigratedBase();
        $firstToken = $this->extractToken($this->runPrepareAddressCommand());

        $secondToken = $this->extractToken($this->runPrepareAddressCommand());

        $this->assertNotSame($firstToken, $secondToken);
        $this->assertFalse($this->getAdministrationSetupToken()->isValid($firstToken));
        $this->assertTrue($this->getAdministrationSetupToken()->isValid($secondToken));
    }

    public function testKeyFileWithoutHashSaysThePageAsksThePasswordOnly(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::ENCRYPTION_KEY . "\n");
        $this->createDatabaseSchema(self::bootKernel());

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringEndsWith("\nOpen it in a browser: the setup page asks the administrator password.\n", $executionResult->getOutput());
    }

    public function testKeyVariableWithoutHashPrintsNoAddressAndDeletesALeftoverTokenFile(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com');
        $this->bootWithoutKeyOnMigratedBase();
        $this->assertCommandIsSuccessful($this->runPrepareAddressCommand());
        $this->assertFileExists($this->getSetupTokenHashFilePath());
        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ENCRYPTION_KEY);
        self::bootKernel();

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame('', $executionResult->getErrorOutput());
        $this->assertFileDoesNotExist($this->getSetupTokenHashFilePath());
    }

    public function testHashWithoutKeyAndEncryptedDataSaysThePageAsksTheExistingKeyOnly(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com');
        $this->replaceEncryptionKeyEnvironmentValue(self::ENCRYPTION_KEY);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_van',
            'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => 'secret-api-key-setup-address-3d81']]],
        ]]);
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringEndsWith("\nOpen it in a browser: the setup page asks the encryption key the stored data was encrypted with.\n", $executionResult->getOutput());
    }

    public function testConfiguredPrintsNothingAndDeletesALeftoverTokenFile(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com');
        $this->bootWithoutKeyOnMigratedBase();
        $this->assertCommandIsSuccessful($this->runPrepareAddressCommand());
        $this->assertFileExists($this->getSetupTokenHashFilePath());
        $this->writeEncryptionKeyFile(self::ENCRYPTION_KEY . "\n");
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame('', $executionResult->getErrorOutput());
        $this->assertFileDoesNotExist($this->getSetupTokenHashFilePath());
    }

    public function testServerNameWithoutHostPrintsThePlaceholderAndHowToReplaceIt(): void
    {
        $this->useDatabaseModeWithServerName(':80');
        $this->bootWithoutKeyOnMigratedBase();

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandIsSuccessful($executionResult);
        $token = $this->extractToken($executionResult);
        $this->assertStringStartsWith("Setup address, valid until the next start: https://YOUR-DOMAIN/admin/setup?token={$token}\n", $executionResult->getOutput());
        $this->assertStringEndsWith("\nSERVER_NAME names no host: replace YOUR-DOMAIN with the public address of the site.\n", $executionResult->getOutput());
    }

    public function testJsonModeIsRefusedWithoutCreatingTheDataDirectory(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($dataDirectory);
        self::bootKernel();

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame("No setup address in json mode: the administration exists in database mode only.\n", $executionResult->getErrorOutput());
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testTokenFileThatCannotBeWrittenFailsWithoutPrintingAToken(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com');
        $this->bootWithoutKeyOnMigratedBase();
        mkdir($this->getSetupTokenHashFilePath());

        $executionResult = $this->runPrepareAddressCommand();

        $this->assertCommandFailed($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame("No setup address: the file \"setup-token.sha256\" cannot be written in the data directory.\n", $executionResult->getErrorOutput());
        $this->assertSame([], glob($this->dataDirectory . '/.setup-token*'));
    }

    public function testQuietShellVerbosityStillPrintsTheAddress(): void
    {
        $this->useDatabaseModeWithServerName('carte.example.com');
        $this->bootWithoutKeyOnMigratedBase();
        self::ensureKernelShutdown();

        // The trait sets $_ENV and $_SERVER only: the child process gets its environment here.
        $commandProcess = new Process(
            ['php', 'bin/console', 'app:setup:prepare-address'],
            dirname(__DIR__, 2),
            [
                'APP_ENV' => 'test',
                'GEOLOC_CONFIG_STORAGE' => 'database',
                'GEOLOC_DATA_DIR' => $this->dataDirectory,
                'GEOLOC_ENCRYPTION_KEY' => '',
                'ADMIN_PASSWORD_HASH' => '',
                'SERVER_NAME' => 'carte.example.com',
                'SHELL_VERBOSITY' => '-1',
            ],
        );
        $commandProcess->mustRun();

        $this->assertMatchesRegularExpression('~\ASetup address, valid until the next start: https://carte\.example\.com/admin/setup\?token=[A-Za-z0-9_-]{43}\n~', $commandProcess->getOutput());
    }

    private function useDatabaseModeWithServerName(string $serverName): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceServerNameEnvironmentValue($serverName);
    }

    private function runPrepareAddressCommand(): ExecutionResult
    {
        return self::runCommand('app:setup:prepare-address', verbosity: OutputInterface::VERBOSITY_QUIET);
    }

    private function extractToken(ExecutionResult $executionResult): string
    {
        $tokenIsPrinted = 1 === preg_match(self::TOKEN_PATTERN, $executionResult->getOutput(), $matches);
        $this->assertTrue($tokenIsPrinted, $executionResult->getDisplay());
        $this->assertArrayHasKey('token', $matches);

        return $matches['token'];
    }
}
