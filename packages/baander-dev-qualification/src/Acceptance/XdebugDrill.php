<?php

declare(strict_types=1);

namespace Baander\DevQualification\Acceptance;

use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\TargetResolver;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;

/**
 * Xdebug in the application image, each scenario in its own disposable container: the pinned
 * version, off by default, line coverage when XDEBUG_MODE=coverage, and the www-data shell's
 * debug-on and debug-off aliases. A failed scenario raises a CommandFailure with the container's
 * exit status.
 */
final class XdebugDrill
{
    /** @param array<string,string> $environment */
    public static function run(string $repository, array $environment): void
    {
        $configuration = ToolingConfiguration::forRepository($repository, $environment);
        $executor = new EngineExecutor(ExecutionContext::bounded($configuration->budgets->seconds('backend'), $environment));
        try {
            $artifacts = Support::temporary('baander-xdebug-check-');
            $target = new TargetResolver($executor, $environment)->resolve($configuration->docker, $artifacts . '/transport');
            $docker = new Client($executor, $target, $environment);
            $image = $docker->resolveImage($configuration->images->role('application'), pull: false)->id;
            $ledger = new ResourceLedger($artifacts . '/resources.json', $docker, $environment);
            $ledger->scoped(function () use ($docker, $ledger, $image): void {
                $version = <<<'CODE'
                $expected = getenv("XDEBUG_VERSION");
                $actual = phpversion("xdebug");
                if (!$expected || $actual !== $expected) {
                    fwrite(STDERR, "Xdebug version mismatch: expected $expected, got $actual\n");
                    exit(1);
                }
                CODE;
                $coverage = <<<'CODE'
                $file = tempnam(sys_get_temp_dir(), "xdebug-smoke-");
                file_put_contents($file, "<?php\nreturn 42;\n");
                xdebug_start_code_coverage();
                require $file;
                $coverage = xdebug_get_code_coverage();
                xdebug_stop_code_coverage();
                unlink($file);
                exit(($coverage[$file][2] ?? null) === 1 ? 0 : 1);
                CODE;
                $aliases = <<<'SH'
                set -e
                shopt -s expand_aliases
                source /home/www-data/.bashrc
                php -r 'exit($argv[1] === "www-data" ? 0 : 1);' "$(id -un)"
                eval "debug-on"
                php -r 'exit(extension_loaded("xdebug") && in_array("debug", xdebug_info("mode"), true) && in_array("develop", xdebug_info("mode"), true) ? 0 : 1);'
                eval "debug-off"
                php -r 'exit(extension_loaded("xdebug") ? 1 : 0);'
                SH;
                foreach ([
                    ['--network', 'none', '--entrypoint', 'php', $image, '-r', $version],
                    ['--network', 'none', $image, 'php', '-r', 'exit(extension_loaded("xdebug") ? 1 : 0);'],
                    ['--network', 'none', '-e', 'XDEBUG_MODE=coverage', $image, 'php', '-r', $coverage],
                    ['--network', 'none', $image, 'bash', '-c', $aliases],
                ] as $arguments) {
                    $container = $ledger->create(ResourceKind::Container, 'baander-xdebug-' . bin2hex(random_bytes(6)), $arguments);
                    $docker->run(['start', '--attach', $container], interactive: true);
                    $status = (int) trim($docker->run(['wait', $container])->stdout);
                    if ($status !== 0) {
                        throw new CommandFailure('Xdebug container check failed.', $status);
                    }
                }
            }, $configuration->budgets->seconds('cleanup'));
            Support::removeTree($artifacts);
            echo "Xdebug container checks passed (4 scenarios).\n";
        } finally {
            $executor->close();
        }
    }
}
