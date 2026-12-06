<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\InvalidConfigurationSourceException;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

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
