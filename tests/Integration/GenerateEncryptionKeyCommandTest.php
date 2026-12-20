<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ExecutionResult;

class GenerateEncryptionKeyCommandTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testPrintsOnlyTheKeyOnStandardOutput(): void
    {
        $executionResult = $this->runCommandOnFreshKernel('app:encryption:generate-key');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}\n$/', $executionResult->getOutput());
        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY', $executionResult->getErrorOutput());
        $this->assertStringContainsString('<GEOLOC_DATA_DIR>/encryption.key, readable by its owner only (chmod 600)', $executionResult->getErrorOutput());
    }

    public function testEachRunPrintsANewKey(): void
    {
        $firstEncryptionKey = $this->generateEncryptionKey();
        $secondEncryptionKey = $this->generateEncryptionKey();

        $this->assertNotSame($firstEncryptionKey, $secondEncryptionKey);
    }

    public function testGeneratedKeyIsAcceptedByThePrepareCommandInDatabaseMode(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceEncryptionKeyEnvironmentValue($this->generateEncryptionKey());

        $executionResult = $this->runCommandOnFreshKernel('app:configuration:prepare-source');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame("database\n", $executionResult->getOutput());
        $this->assertStringContainsString('Administration disabled: no password hash', $executionResult->getErrorOutput());
        $this->assertStringNotContainsString('no encryption key', $executionResult->getErrorOutput());
    }

    private function generateEncryptionKey(): string
    {
        return trim($this->runCommandOnFreshKernel('app:encryption:generate-key')->getOutput());
    }

    private function runCommandOnFreshKernel(string $commandName): ExecutionResult
    {
        self::bootKernel();

        return self::runCommand($commandName);
    }
}
