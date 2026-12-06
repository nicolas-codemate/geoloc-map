<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\InvalidConfigurationSourceException;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

class PrepareConfigurationSourceCommandTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testJsonSourcePrintsJsonAndDoesNotCreateTheDataDirectory(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('json');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
        $this->assertDirectoryDoesNotExist($dataDirectory);
    }

    public function testDatabaseSourcePrintsDatabaseAndCreatesTheDataDirectory(): void
    {
        $dataDirectory = $this->useMissingDataDirectory('database');

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("database\n", $commandTester->getDisplay());
        $this->assertDirectoryExists($dataDirectory);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyDataDirectoryProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['  '];
    }

    #[DataProvider('emptyDataDirectoryProvider')]
    public function testJsonSourceIgnoresAnEmptyDataDirectory(string $emptyDataDirectory): void
    {
        $this->useMissingDataDirectory('json');
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', $emptyDataDirectory);

        $commandTester = $this->runPrepareCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame("json\n", $commandTester->getDisplay());
    }

    public function testDatabaseSourceRefusesAnEmptyDataDirectory(): void
    {
        $this->useMissingDataDirectory('database');
        $this->setTestEnvironmentVariable('GEOLOC_DATA_DIR', '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Environment variable "GEOLOC_DATA_DIR" must be a path, got an empty value.');

        $this->runPrepareCommand();
    }

    public function testUnknownSourceFailsWithTheAcceptedValues(): void
    {
        $this->useMissingDataDirectory('sqlite');

        $this->expectException(InvalidConfigurationSourceException::class);
        $this->expectExceptionMessage('Invalid value "sqlite" for GEOLOC_CONFIG_SOURCE. Accepted values: json, database.');

        $this->runPrepareCommand();
    }

    private function useMissingDataDirectory(string $configurationSource): string
    {
        $dataDirectory = $this->useTemporarySqliteDatabase($configurationSource);
        rmdir($dataDirectory);

        return $dataDirectory;
    }

    private function runPrepareCommand(): CommandTester
    {
        $kernel = self::bootKernel();
        $commandTester = new CommandTester((new Application($kernel))->find('app:configuration-source:prepare'));
        $commandTester->execute([]);

        return $commandTester;
    }
}
