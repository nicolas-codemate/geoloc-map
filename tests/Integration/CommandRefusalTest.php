<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\ConfigurationBackupStore;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ExecutionResult;

/**
 * Runs every command of the application, so a new command of the database that does not refuse the json mode fails here.
 */
class CommandRefusalTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const array COMMANDS_ACCEPTING_THE_JSON_MODE = [
        'app:configuration:prepare-source',
        'app:encryption:generate-key',
        'app:encryption:verify',
    ];

    private const array COMMANDS_THAT_NEVER_READ_THE_STORAGE_MODE = [
        'app:encryption:generate-key',
    ];

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    #[DataProvider('verbosityProvider')]
    public function testEveryCommandOfTheDatabaseRefusesTheJsonModeOnOneLineOfTheErrorOutput(int $verbosity): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($dataDirectory);
        self::bootKernel();

        $commandsOfTheDatabase = $this->listApplicationCommandsExcept(self::COMMANDS_ACCEPTING_THE_JSON_MODE);

        $this->assertCount(9, $commandsOfTheDatabase);
        foreach ($commandsOfTheDatabase as $commandName => $command) {
            $executionResult = $this->runWithPlaceholderArguments($command, $verbosity);

            $this->assertRefusedOnOneLineOfTheErrorOutput($executionResult, $commandName);
            $this->assertMatchesRegularExpression('/\bjson\b/', $executionResult->getErrorOutput(), $commandName);
            $this->assertDirectoryDoesNotExist($dataDirectory, $commandName);
        }
    }

    #[DataProvider('verbosityProvider')]
    public function testEveryCommandThatReadsTheStorageModeRefusesAnInvalidOne(int $verbosity): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('databse');
        rmdir($dataDirectory);
        self::bootKernel();

        foreach ($this->listApplicationCommandsExcept(self::COMMANDS_THAT_NEVER_READ_THE_STORAGE_MODE) as $commandName => $command) {
            $executionResult = $this->runWithPlaceholderArguments($command, $verbosity);

            $this->assertRefusedOnOneLineOfTheErrorOutput($executionResult, $commandName);
            $this->assertSame("Invalid value \"databse\" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.\n", $executionResult->getErrorOutput(), $commandName);
            $this->assertDirectoryDoesNotExist($dataDirectory, $commandName);
        }
    }

    #[DataProvider('verbosityProvider')]
    public function testUnreadableBaseIsAnErrorLineWithoutTheMessageOfTheDriver(int $verbosity): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([['mapName' => 'stored_map']]);
        $this->assertCommandIsSuccessful(self::runCommand('app:backup:create'));
        $backupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $backupStore);
        $backupId = $backupStore->list()[0]->id;
        self::ensureKernelShutdown();
        array_map(unlink(...), glob($dataDirectory . '/geoloc-map.sqlite*') ?: []);
        file_put_contents($dataDirectory . '/geoloc-map.sqlite', 'not a SQLite base');
        self::bootKernel();

        $expectedErrorLineStarts = [
            'app:configuration:export' => 'Export refused: the base cannot be read (Doctrine\\DBAL\\',
            'app:encryption:verify' => 'Check stopped: the base cannot be read (Doctrine\\DBAL\\',
            'app:backup:restore' => 'Restore refused: the base cannot be read (Doctrine\\DBAL\\',
        ];
        foreach ($expectedErrorLineStarts as $commandName => $expectedErrorLineStart) {
            $executionResult = self::runCommand($commandName, 'app:backup:restore' === $commandName ? ['backup-id' => $backupId] : [], verbosity: $verbosity);

            $this->assertRefusedOnOneLineOfTheErrorOutput($executionResult, $commandName);
            $this->assertStringStartsWith($expectedErrorLineStart, $executionResult->getErrorOutput());
            $this->assertStringNotContainsString('SQLSTATE', $executionResult->getErrorOutput());
        }
    }

    public function testQuietVerbosityStillShowsTheErrorOfAFailedCommand(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => '/missing.json'], verbosity: OutputInterface::VERBOSITY_QUIET);

        $this->assertCommandFailed($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertStringContainsString('[ERROR] Cannot read the file /missing.json.', $executionResult->getErrorOutput());
    }

    public function testSilentVerbosityShowsNoError(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => '/missing.json'], verbosity: OutputInterface::VERBOSITY_SILENT);

        $this->assertCommandFailed($executionResult);
        $this->assertSame('', $executionResult->getDisplay());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function verbosityProvider(): iterable
    {
        yield 'normal' => [OutputInterface::VERBOSITY_NORMAL];
        yield 'quiet, as with SHELL_VERBOSITY=-1' => [OutputInterface::VERBOSITY_QUIET];
    }

    private function assertRefusedOnOneLineOfTheErrorOutput(ExecutionResult $executionResult, string $commandName): void
    {
        $this->assertSame(Command::FAILURE, $executionResult->statusCode, $commandName);
        $this->assertSame('', $executionResult->getOutput(), $commandName);
        $this->assertMatchesRegularExpression('/\A[^\n]+\n\z/', $executionResult->getErrorOutput(), $commandName);
    }

    /**
     * @param list<string> $excludedCommandNames
     *
     * @return array<string, Command>
     */
    private function listApplicationCommandsExcept(array $excludedCommandNames): array
    {
        $this->assertNotNull(self::$kernel);
        $applicationCommands = array_filter(
            (new Application(self::$kernel))->all(),
            static fn (string $commandName): bool => str_starts_with($commandName, 'app:'),
            ARRAY_FILTER_USE_KEY,
        );

        return array_diff_key($applicationCommands, array_flip($excludedCommandNames));
    }

    private function runWithPlaceholderArguments(Command $command, int $verbosity): ExecutionResult
    {
        $placeholderArguments = [];
        foreach ($command->getDefinition()->getArguments() as $argument) {
            if ($argument->isRequired()) {
                $placeholderArguments[$argument->getName()] = 'placeholder';
            }
        }

        return self::runCommand((string) $command->getName(), $placeholderArguments, verbosity: $verbosity);
    }
}
