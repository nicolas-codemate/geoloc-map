<?php

declare(strict_types=1);

namespace App\Tests\Integration;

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

    private const array JSON_MODE_REFUSALS = [
        'app:backup:check-schedule' => 'GEOLOC_CONFIG_STORAGE is json: scheduled backups need database mode, there is no database to back up. Remove the scheduler service or switch to database mode.',
        'app:backup:create' => 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to back up.',
        'app:backup:list' => 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup.',
        'app:backup:restore' => 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to restore into.',
        'app:backup:send-to-destinations' => 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup to send.',
        'app:configuration:describe-geoloc-objects' => 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.',
        'app:configuration:export' => 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to export.',
        'app:configuration:import' => 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.',
        'app:setup:prepare-address' => 'No setup address in json mode: the administration exists in database mode only.',
    ];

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

        $this->assertEqualsCanonicalizing(array_keys(self::JSON_MODE_REFUSALS), array_keys($commandsOfTheDatabase));
        foreach ($commandsOfTheDatabase as $commandName => $command) {
            $executionResult = $this->runWithPlaceholderArguments($command, $verbosity);

            $this->assertRefusedOnOneLineOfTheErrorOutput($executionResult, $commandName);
            $this->assertSame(self::JSON_MODE_REFUSALS[$commandName] . "\n", $executionResult->getErrorOutput());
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
        file_put_contents($dataDirectory . '/geoloc-map.sqlite', 'not a SQLite base');
        self::bootKernel();

        $expectedErrorLineStarts = [
            'app:configuration:describe-geoloc-objects' => 'GEOLOC_OBJECTS not checked: the base cannot be read.',
            'app:configuration:export' => 'Export refused: the base cannot be read (Doctrine\\DBAL\\',
            'app:encryption:verify' => 'Check stopped: the base cannot be read (Doctrine\\DBAL\\',
        ];
        foreach ($expectedErrorLineStarts as $commandName => $expectedErrorLineStart) {
            $executionResult = self::runCommand($commandName, verbosity: $verbosity);

            $this->assertRefusedOnOneLineOfTheErrorOutput($executionResult, $commandName);
            $this->assertStringStartsWith($expectedErrorLineStart, $executionResult->getErrorOutput());
            $this->assertStringNotContainsString('SQLSTATE', $executionResult->getErrorOutput());
        }
    }

    public function testQuietVerbosityStillShowsTheErrorOfAFailedCommand(): void
    {
        $this->useTemporarySqliteDatabase('database');
        self::bootKernel();

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => '/missing.json'], verbosity: OutputInterface::VERBOSITY_QUIET);

        $this->assertCommandFailed($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertStringContainsString('[ERROR] Cannot read the file /missing.json.', $executionResult->getErrorOutput());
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
        $this->assertCommandFailed($executionResult, $commandName);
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
        $applicationCommands = (new Application(self::$kernel))->all('app');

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
