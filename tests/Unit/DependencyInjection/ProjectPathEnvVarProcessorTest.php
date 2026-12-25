<?php

declare(strict_types=1);

namespace App\Tests\Unit\DependencyInjection;

use App\DependencyInjection\ProjectPathEnvVarProcessor;
use App\Exception\InvalidPathEnvironmentVariableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProjectPathEnvVarProcessorTest extends TestCase
{
    private const string PROJECT_DIR = '/app';

    private ProjectPathEnvVarProcessor $processor;

    protected function setUp(): void
    {
        $this->processor = new ProjectPathEnvVarProcessor(self::PROJECT_DIR);
    }

    #[DataProvider('resolvedPathsProvider')]
    public function testResolvesThePathAgainstTheProjectDirectory(string $environmentValue, string $expectedPath): void
    {
        $resolvedPath = $this->processor->getEnv('project_path', 'GEOLOC_DATA_DIR', fn () => $environmentValue);

        $this->assertSame($expectedPath, $resolvedPath);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function resolvedPathsProvider(): iterable
    {
        yield 'absolute path is kept' => ['/srv/geoloc/data', '/srv/geoloc/data'];
        yield 'path starting with ./ is under the project directory' => ['./var/data', '/app/var/data'];
        yield 'bare relative path is under the project directory' => ['var/data', '/app/var/data'];
        yield 'trailing slash is removed' => ['/srv/geoloc/data/', '/srv/geoloc/data'];
        yield 'trailing slash of a relative path is removed' => ['var/data/', '/app/var/data'];
        yield 'surrounding spaces are removed' => ['  var/data  ', '/app/var/data'];
        yield 'filesystem root is kept' => ['/', '/'];
    }

    #[DataProvider('invalidValuesProvider')]
    public function testThrowsWhenTheValueIsNotAPath(mixed $environmentValue): void
    {
        $this->expectException(InvalidPathEnvironmentVariableException::class);
        $this->expectExceptionMessage('GEOLOC_DATA_DIR');

        $this->processor->getEnv('project_path', 'GEOLOC_DATA_DIR', fn () => $environmentValue);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValuesProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'only spaces' => ['   '];
        yield 'null' => [null];
        yield 'integer' => [42];
    }
}
