<?php

declare(strict_types=1);

namespace Baander\Images\Build;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Filesystem\AtomicFile;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\TargetResolver;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;

final class Command
{
    /** Enough of a BuildKit log to hold its failure summary: the failed step, its last output lines and the Dockerfile excerpt. */
    private const int FAILURE_LOG_LINES = 100;

    /** @param list<string> $arguments
     * @param array<string,string> $environment
     */
    public static function main(array $arguments, string $source, array $environment): int
    {
        $values = ['tag' => [], 'cache-from' => [], 'cache-to' => []];
        $buildx = false;
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if ($argument === '--buildx') {
                $buildx = true;
                continue;
            }
            $key = substr($argument, 2);
            if (!str_starts_with($argument, '--') || !in_array($key, ['source', 'target', 'revision', 'tag', 'cache-from', 'cache-to', 'builder', 'compose-env', 'log'], true)) {
                throw new \InvalidArgumentException('Unknown build argument: ' . $argument);
            }
            $value = array_shift($arguments);
            if ($value === null || $value === '' || str_starts_with($value, '--')) {
                throw new \InvalidArgumentException('Missing value for ' . $argument);
            }
            if (in_array($key, ['tag', 'cache-from', 'cache-to'], true)) {
                $values[$key][] = $value;
            } else {
                $values[$key] = $value;
            }
        }
        $source = $values['source'] ?? $source;
        $target = $values['target'] ?? null;
        $tags = $values['tag'];
        if (!is_string($target) || $tags === []) {
            throw new \InvalidArgumentException('Use php scripts/build-application.php --target TARGET --tag IMAGE [--source DIRECTORY] [--revision REVISION] [--buildx [--builder NAME]] [--cache-from VALUE] [--cache-to VALUE] [--compose-env FILE] [--log FILE].');
        }
        ApplicationLayout::load($source . '/packages/baander-configuration/resources/application-layout.json');
        $configuration = ToolingConfiguration::forRepository($source, $environment);
        $options = new BuildOptions($buildx, array_slice($tags, 1), $values['cache-from'], $values['cache-to'], $values['builder'] ?? null);
        // A requested log stays where the caller put it; the default one survives only a failure.
        // Removing an earlier requested log keeps a failure before the build from showing its tail.
        $requestedLog = $values['log'] ?? null;
        if ($requestedLog !== null && (file_exists($requestedLog) || is_link($requestedLog)) && !unlink($requestedLog)) {
            throw new \RuntimeException('Cannot replace the previous build log: ' . $requestedLog);
        }
        $processes = new EngineExecutor(new ExecutionContext($environment));
        $temporary = sys_get_temp_dir() . '/baander.app-build-' . bin2hex(random_bytes(8));
        $failure = null;
        $logPath = $requestedLog ?? $temporary . '/build.log';
        try {
            $docker = new Client($processes, new TargetResolver($processes, $environment)->resolve($configuration->docker, $temporary), $environment);
            $id = new ApplicationImage($docker, $configuration->images)->build($source, $target, $values['revision'] ?? 'unknown', $tags[0], logPath: $logPath, options: $options);
            if (isset($values['compose-env'])) {
                $image = json_decode($docker->run(['image', 'inspect', $id])->stdout, true, flags: JSON_THROW_ON_ERROR);
                $layout = ApplicationLayout::fromImage($image[0]);
                AtomicFile::write($values['compose-env'], 'BAANDER_APPLICATION_IMAGE=' . $id . "\nAPP_HOME=" . $layout->root . "\n");
            }
            fwrite(STDOUT, $id . "\n");
        } catch (\Throwable $error) {
            $failure = $error;
            $message = $error->getMessage();
            if (is_file($logPath)) {
                fwrite(STDERR, self::tail($logPath));
                $message .= str_contains($message, $logPath) ? '' : ' See ' . $logPath;
            }
            throw new \RuntimeException($message, $error->getCode(), $error);
        } finally {
            $cleanupFailure = null;
            $retainedLog = $failure !== null && $requestedLog === null ? $logPath : null;
            try {
                $processes->close();
                if (is_dir($temporary)) {
                    foreach (glob($temporary . '/*') ?: [] as $file) {
                        if ($file === $retainedLog) {
                            continue;
                        }
                        if (!unlink($file)) {
                            throw new \RuntimeException('Cannot remove build transport file: ' . $file);
                        }
                    }
                    if (($retainedLog === null || !is_file($retainedLog)) && !rmdir($temporary)) {
                        throw new \RuntimeException('Cannot remove build workspace: ' . $temporary);
                    }
                }
            } catch (\Throwable $error) {
                $cleanupFailure = $error;
            }
            if ($cleanupFailure !== null) {
                if ($failure === null) {
                    throw $cleanupFailure;
                }
                fwrite(STDERR, 'Build cleanup failed: ' . $cleanupFailure->getMessage() . "\n");
            }
        }
        return 0;
    }

    private static function tail(string $logPath): string
    {
        return (file($logPath) ?: [])
            |> (static fn(array $lines): array => array_slice($lines, -self::FAILURE_LOG_LINES))
            |> (static fn(array $lines): string => rtrim(implode('', $lines), "\n") . "\n");
    }
}
