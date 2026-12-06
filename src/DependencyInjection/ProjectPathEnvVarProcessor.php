<?php

declare(strict_types=1);

namespace App\DependencyInjection;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

use function is_string;

/**
 * Resolves a relative path against the project directory, because the web
 * worker and the console do not run from the same working directory.
 *
 * Usage: %env(project_path:GEOLOC_DATA_DIR)%
 */
final readonly class ProjectPathEnvVarProcessor implements EnvVarProcessorInterface
{
    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    public function getEnv(string $prefix, string $name, Closure $getEnv): string
    {
        $value = $getEnv($name);

        if (!is_string($value)) {
            throw new RuntimeException(
                sprintf('Environment variable "%s" must be a path, got "%s".', $name, get_debug_type($value))
            );
        }

        $trimmedValue = trim($value);

        if ('' === $trimmedValue) {
            throw new RuntimeException(sprintf('Environment variable "%s" must be a path, got an empty value.', $name));
        }

        return $this->removeTrailingSlashes($this->resolveAgainstProjectDir($trimmedValue));
    }

    public static function getProvidedTypes(): array
    {
        return [
            'project_path' => 'string',
        ];
    }

    private function resolveAgainstProjectDir(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }

        if (str_starts_with($path, './')) {
            return $this->projectDir . '/' . substr($path, 2);
        }

        return $this->projectDir . '/' . $path;
    }

    private function removeTrailingSlashes(string $path): string
    {
        $pathWithoutTrailingSlashes = rtrim($path, '/');

        if ('' === $pathWithoutTrailingSlashes) {
            return '/';
        }

        return $pathWithoutTrailingSlashes;
    }
}
