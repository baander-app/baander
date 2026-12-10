<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DependencyInjection;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * Resolves the container's log directory at runtime, so one compiled container serves
 * containers that each write to their own directory. An empty value yields '' for a
 * `default:` processor to replace with `kernel.logs_dir`.
 */
final class LogDirectoryEnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        $directory = $getEnv($name);
        if ($directory === null || $directory === '') {
            return '';
        }
        if (!is_string($directory) || !str_starts_with($directory, '/') || str_contains($directory, "\0")
            || preg_match('~(?:^|/)\.\.?(?:/|$)~', $directory) === 1) {
            throw new \LogicException('BAANDER_LOG_DIR must be an absolute directory without traversal segments.');
        }

        return rtrim($directory, '/') ?: '/';
    }

    public static function getProvidedTypes(): array
    {
        return ['baander_log_dir' => 'string'];
    }
}
