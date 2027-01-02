<?php

declare(strict_types=1);

namespace Baander\DevEnvironment;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\TargetResolver;
use Baander\DevEnvironment\Configuration\LocalConfiguration;
use Baander\DevEnvironment\Configuration\MediaMounts;
use Baander\DevEnvironment\Controller\ControllerPayload;
use Baander\DevEnvironment\Controller\Supervisor;
use Baander\DevEnvironment\Host\CapturedConnections;
use Baander\DevEnvironment\Host\HostSetup;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Release\ReleaseHandover;
use Baander\DevEnvironment\Release\Updater;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\Runtime\InstanceBootstrap;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\State\RetainedState;
use Baander\Filesystem\Paths;
use Baander\Images\Build\Source;
use Baander\Process\Arguments\Words;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;

final class Cli
{
    private const array COMMANDS = ['host-setup', 'up', 'status', 'down', 'remove', 'reset', 'update', 'recover', 'logs', 'restart', 'exec', 'url'];

    /** @param list<string> $arguments
     * @return array<string,mixed>
     */
    public static function parse(array $arguments): array
    {
        $options = [
            'state-root' => null,
            'instance' => null,
            'media' => [],
            'share-path' => [],
            'docker-context' => null,
            'docker-host' => null,
            'docker-executable' => null,
            'environment-file' => null,
            'adopt' => null,
            'handover' => null,
            'loopback-port' => null,
            'install-trust' => false,
            'inspect' => false,
            'json' => false,
            'automatic' => false,
            'retry' => false,
            'delete-data' => false,
            'workers-removed' => false,
            'follow' => false,
            'service' => 'app',
            'user' => null,
            'command-env' => null,
            'shell-command-env' => null,
            'arguments' => [],
            'help' => false,
        ];
        $position = 0;
        while (isset($arguments[$position]) && str_starts_with($arguments[$position], '-')) {
            $option = $arguments[$position++];
            if (in_array($option, ['--help', '-h'], true)) {
                return [...$options, 'help' => true, 'command' => null];
            }
            if ($option === '--state-root') {
                $options['state-root'] = self::value($arguments, $position, $option);
            } elseif (str_starts_with($option, '--state-root=')) {
                $options['state-root'] = substr($option, 13);
            } else {
                throw new \InvalidArgumentException('Unknown global option: ' . $option);
            }
        }
        $command = $arguments[$position++] ?? '';
        if (!in_array($command, [...self::COMMANDS, ReleaseHandover::COMMAND], true)) {
            throw new \InvalidArgumentException('Choose a development command: ' . implode(', ', self::COMMANDS));
        }
        $options['command'] = $command;
        $flags = match ($command) {
            'host-setup' => ['install-trust', 'inspect'], 'status' => ['json'],
            'up', 'down', 'recover' => ['workers-removed'], 'update' => ['automatic', 'retry', 'workers-removed'],
            'logs' => ['follow'], 'reset' => ['delete-data'], default => [],
        };
        $values = match ($command) {
            'host-setup' => ['share-path'],
            'up' => ['instance', 'media', 'docker-context', 'docker-host', 'docker-executable', 'environment-file', 'adopt', 'loopback-port'],
            'exec' => ['instance', 'service', 'user', 'command-env', 'shell-command-env'],
            'logs', 'restart' => ['instance', 'service'], ReleaseHandover::COMMAND => ['instance', 'handover'], default => ['instance'],
        };
        while (isset($arguments[$position])) {
            $argument = $arguments[$position++];
            if ($command === 'exec' && ($argument === '--' || !str_starts_with($argument, '-'))) {
                $options['arguments'] = [...($argument === '--' ? [] : [$argument]), ...array_slice($arguments, $position)];
                break;
            }
            if ($argument === '--help' || $argument === '-h') {
                $options['help'] = true;
                continue;
            }
            $nameAndValue = substr($argument, 2);
            [$name, $inline] = array_pad(explode('=', $nameAndValue, 2), 2, null);
            if (str_starts_with($argument, '--') && in_array($name, $flags, true) && $inline === null) {
                $options[$name] = true;
            } elseif (str_starts_with($argument, '--') && in_array($name, $values, true)) {
                $value = $inline ?? self::value($arguments, $position, $argument);
                if ($name === 'media' || $name === 'share-path') {
                    $options[$name][] = $value;
                } else {
                    $options[$name] = $value;
                }
            } else {
                throw new \InvalidArgumentException('Unknown ' . $command . ' option: ' . $argument);
            }
        }
        if ($command === 'up' && !in_array($options['instance'], [null, 'persistent'], true)) {
            throw new \InvalidArgumentException('The up command accepts only --instance persistent; omit it for a preview.');
        }
        if ($options['loopback-port'] !== null) {
            if ($options['instance'] !== null) {
                throw new \InvalidArgumentException('Only a preview takes --loopback-port.');
            }
            $port = filter_var($options['loopback-port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
            $options['loopback-port'] = $port !== false ? $port : throw new \InvalidArgumentException('--loopback-port takes a port from 1024 to 65535.');
        }
        if (!in_array($options['service'], ['app', 'nginx', 'postgres', 'redis', 'vite'], true)) {
            throw new \InvalidArgumentException('Unknown development service: ' . $options['service']);
        }
        if ($options['automatic'] && $options['workers-removed']) {
            throw new \InvalidArgumentException('An automatic update cannot state that containers were removed.');
        }
        if ($options['command-env'] !== null && $options['shell-command-env'] !== null) {
            throw new \InvalidArgumentException('Choose --command-env or --shell-command-env.');
        }
        return $options;
    }

    /** @param list<string> $arguments */
    private static function value(array $arguments, int &$position, string $option): string
    {
        if (!isset($arguments[$position]) || str_starts_with($arguments[$position], '--')) {
            throw new \InvalidArgumentException('Missing value for ' . $option);
        }
        return $arguments[$position++];
    }

    /** @param array<string,mixed> $options
     * @param array<string,string>|null $environment
     * @return non-empty-list<string>
     */
    public static function execCommand(array $options, ?array $environment = null): array
    {
        $command = $options['arguments'];
        $variable = $options['command-env'] ?? $options['shell-command-env'];
        if ($variable !== null) {
            if ($command !== []) {
                throw new WorkflowError('Choose command arguments or a command environment variable.');
            }
            $value = ($environment ?? getenv())[$variable] ?? false;
            if ($value === false || trim($value) === '') {
                throw new WorkflowError('The command environment variable is empty or missing.');
            }
            $command = $options['shell-command-env'] !== null ? ['bash', '-c', $value] : Words::split($value);
        }
        if ($command === []) {
            throw new WorkflowError('Supply a command after exec --.');
        }
        return $command;
    }

    /** @return array{string,string} */
    public static function repositoryContext(CommandExecutor $runner, string $directory): array
    {
        $root = trim($runner->run(new ProcessSpec(['git', 'rev-parse', '--show-toplevel'], cwd: $directory, processGroup: true))->stdout);
        $remote = $runner->run(new ProcessSpec(['git', 'remote', 'get-url', 'origin'], cwd: $root, processGroup: true), new CompletionPolicy(null));
        if ($remote->exitCode === 0) {
            $identity = trim($remote->stdout);
        } else {
            $common = trim($runner->run(new ProcessSpec(['git', 'rev-parse', '--git-common-dir'], cwd: $root, processGroup: true))->stdout);
            $identity = Paths::resolvedPath(str_starts_with($common, '/') ? $common : $root . '/' . $common);
        }
        return [$root, $identity];
    }

    /** @param array<string,string> $environment
     * @return array<string,mixed>
     */
    public static function dockerTarget(CommandExecutor $runner, ToolingConfiguration $configuration, string $directory, array $environment): array
    {
        $target = new TargetResolver($runner, $environment)->resolve($configuration->docker, $directory);
        $docker = new Client($runner, $target, ProcessEnvironment::clean($environment));
        $docker->assertLocalPublishedPorts();
        if (!str_starts_with($target->endpoint, 'unix:///') || preg_match('/[\x00-\x1f\x7f,"]/', substr($target->endpoint, 7)) === 1) {
            throw new WorkflowError('The local development worker controller requires a representable daemon-visible Unix socket.');
        }
        $docker->validateIdentity();
        $docker->requireCompose();
        return $target->toArray();
    }

    private static function within(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with($path, rtrim($parent, '/') . '/');
    }

    public static function validateStateRoot(InstanceStateStore $store, string $root): void
    {
        if (self::within(Paths::resolvedPath($store->root), Paths::resolvedPath($root))) {
            throw new WorkflowError('Development state must be outside the worktree.');
        }
    }

    /** @param list<array<string,mixed>> $media */
    public static function validateMediaState(array $media, string $stateRoot): void
    {
        $state = Paths::resolvedPath($stateRoot);
        foreach ($media as $mount) {
            $source = Paths::resolvedPath($mount['source']);
            if (self::within($source, $state) || self::within($state, $source)) {
                throw new WorkflowError('Media directories must not contain development state or be inside it.');
            }
        }
    }

    /** @param array<string,mixed> $options
     * @param array<string,string>|null $environment
     * @param array<string,mixed>|null $local
     * @return array<string,mixed>
     */
    public static function configure(InstanceStateStore $store, CommandExecutor $runner, string $root, string $repository, array $options, ?array $environment = null, ?ToolingConfiguration $configuration = null, ?array $local = null): array
    {
        self::validateStateRoot($store, $root);
        $environment ??= getenv();
        $local ??= LocalConfiguration::load($runner, $root, $environment);
        $configuration ??= self::configuration($options, $environment, $local);
        $connections = new CapturedConnections($runner, ProcessEnvironment::clean($environment));
        $libraries = LocalConfiguration::libraries($runner, $root, $local);
        $layout = ApplicationLayout::load($root . '/packages/baander-configuration/resources/application-layout.json');
        $explicit = [];
        foreach ($options['media'] as $value) {
            $parts = explode('=', $value, 2);
            $source = Paths::resolvedPath($parts[0]);
            $explicit[] = ['source' => $source, 'target' => $parts[1] ?? $source];
        }
        $configured = array_map(
            static fn(array $library): array => [
                'source' => $library['source'],
                'target' => $library['target'],
            ],
            $libraries ?? [],
        );
        self::validateMediaState([...$configured, ...$explicit], $store->root);
        $identity = $options['instance'] ?? ProcessEnvironment::previewId($root, $repository);
        $observed = $store->load($identity);
        $instance = $observed;
        try {
            if ($instance !== null && $instance['repository'] !== $repository) {
                throw new WorkflowError('The saved instance belongs to another repository.');
            }
            $previous = $instance;
            if ($previous === null && $identity !== 'persistent' && $explicit === []) {
                $persistent = $store->load('persistent');
                $previous = ($persistent['repository'] ?? null) === $repository ? $persistent : null;
            }
            $savedLibraries = $previous['libraries'] ?? [];
            $media = $previous['media'] ?? [];
            if ($libraries !== null) {
                $owned = array_column($savedLibraries, 'target');
                $media = $media
                    |> (static fn(array $mounts): array => array_filter(
                        $mounts,
                        static fn(array $mount): bool => !in_array($mount['target'], $owned, true),
                    ))
                    |> array_values(...);
                $savedLibraries = $libraries;
            } elseif ($explicit !== []) {
                $owned = array_column($savedLibraries, 'target');
                $media = $media
                    |> (static fn(array $mounts): array => array_filter(
                        $mounts,
                        static fn(array $mount): bool => in_array($mount['target'], $owned, true),
                    ))
                    |> array_values(...);
            }
            foreach ([...$configured, ...$explicit] as $mount) {
                $media = $media
                    |> (static fn(array $mounts): array => array_filter(
                        $mounts,
                        static fn(array $saved): bool => $saved['target'] !== $mount['target'],
                    ))
                    |> array_values(...);
                $media[] = $mount;
            }
            foreach ($savedLibraries as $index => $library) {
                foreach ($media as $mount) {
                    if ($mount['target'] === $library['target']) {
                        $savedLibraries[$index]['source'] = $mount['source'];
                    }
                }
            }
            $applicationEnvironment = self::jsonOption($options['environment-file']) ?? [];
            $adoption = self::jsonOption($options['adopt']);
            if ($applicationEnvironment === [] && $instance !== null && is_file($store->directory($identity) . '/env.json')) {
                $applicationEnvironment = new ComposeRuntime($store, $runner, $connections)->environment($instance);
            }
            $reservedTargets = array_column(array_diff_key($instance['state_mounts'] ?? [], ['media' => true]), 'target');
            $media = new MediaMounts($layout)->preflight($media, $store->root, $applicationEnvironment, $reservedTargets);
            if ($identity !== 'persistent') {
                ComposeRuntime::assertPreviewDotenv($root);
            }
            new RetainedState($store, $runner, $environment, $configuration->budgets->seconds('process'))->convert($identity);
            $converted = $store->load($identity);
            if ($converted !== null && $converted != $observed) {
                $previousConfiguration = $observed ?? [];
                $currentConfiguration = $converted;
                foreach (['version', 'docker', 'release', 'prepared_release'] as $field) {
                    unset($previousConfiguration[$field], $currentConfiguration[$field]);
                }
                if ($previousConfiguration !== $currentConfiguration) {
                    throw new WorkflowError('Instance configuration changed during preflight; retry with its current state.');
                }
                foreach (['version', 'docker', 'release', 'prepared_release'] as $field) {
                    if (array_key_exists($field, $converted)) {
                        $instance[$field] = $converted[$field];
                    }
                }
                $observed = $converted;
            }
            $lock = $store->lock($identity);
            if ($store->load($identity) != $observed) {
                throw new WorkflowError('Instance configuration changed during preflight; retry with its current state.');
            }
            if (
                $instance !== null
                && $media !== ($instance['media'] ?? [])
                && $instance['phase'] !== 'stopped'
            ) {
                throw new WorkflowError('Stop this instance before changing its media mounts.');
            }
            $instance ??= [
                'id' => $identity,
                'kind' => $identity === 'persistent' ? 'persistent' : 'preview',
                'hostname' => $identity === 'persistent' ? 'baander.test' : $identity . '.baander.test',
                'project' => $store->project($identity),
                'repository' => $repository,
                'worktree' => $root,
                'phase' => 'configured',
                'version' => 1,
                'docker' => self::dockerTarget($runner, $configuration, $store->directory($identity) . '/transport-' . (random_bytes(8) |> bin2hex(...)), $environment),
            ];
            $instance['tooling'] = $configuration->toArray();
            $instance['media'] = $media;
            $instance['libraries'] = $savedLibraries;
            unset($instance['loopback_port']);
            if ($options['loopback-port'] !== null) {
                $instance['loopback_port'] = $options['loopback-port'];
            }
            $instance = new InstanceBootstrap($store, $runner, $connections)->configure(
                $instance,
                environment: $applicationEnvironment,
                adoption: $adoption,
            );
            $store->save($identity, $instance);
            return $instance;
        } finally {
            ($lock ?? null)?->release();
        }
    }

    /** @return array<string,mixed>|null */
    private static function jsonOption(?string $path): ?array
    {
        if ($path === null) {
            return null;
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new WorkflowError('Cannot read configuration file: ' . $path);
        }
        $value = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new WorkflowError('Configuration must be a JSON object: ' . $path);
        }
        return $value;
    }

    /** @param array<string,mixed>|null $instance */
    public static function readyUrl(?array $instance): string
    {
        if ($instance === null || ($instance['phase'] ?? null) !== 'ready' || !($instance['readiness'] ?? null)) {
            throw new WorkflowError('Activation stopped before readiness; inspect instance status before opening its hostname.');
        }
        return 'https://' . $instance['hostname'];
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments): int
    {
        $faulty = $accepted = false;
        $status = self::run($arguments, $faulty, $accepted);
        if (!$faulty) {
            ControllerPayload::report($accepted);
        }
        return $status;
    }

    /**
     * @param list<string> $arguments
     * @param bool $faulty whether the command ended on a fault of this controller, which the one before it may not have
     * @param bool $accepted whether the code of a release accepted a handover of the automatic update
     */
    private static function run(array $arguments, bool &$faulty, bool &$accepted): int
    {
        $environment = getenv();
        try {
            $options = self::parse($arguments);
        } catch (\InvalidArgumentException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return 2;
        }
        if ($options['help']) {
            echo "Manage isolated Baander development instances.\nUsage: php scripts/dev-environment.php [--state-root PATH] COMMAND [OPTIONS]\n",
            'Commands: ', implode(', ', self::COMMANDS), "\n",
            "Host: --install-trust --inspect --share-path PATH\n",
            "Up: --instance persistent --media SOURCE[=TARGET] --docker-context NAME --environment-file PATH --adopt PATH\n",
            "Preview up: --loopback-port PORT\n",
            "Instance commands: --instance ID; status: --json; update: --automatic --retry\n",
            "remove: deletes a preview with its data and refuses the persistent instance\n",
            "reset: --instance ID --delete-data; deletes an instance's data and keeps its address, media mounts and credentials\n",
            "Logs/restart/exec: --service NAME; logs: --follow; exec: --user USER --command-env NAME | --shell-command-env NAME | -- ARGV\n";
            return 0;
        }
        try {
            $store = $options['state-root'] === null ? InstanceStateStore::default($environment) : new InstanceStateStore($options['state-root']);
            $defaults = ToolingConfiguration::defaults();
            $bootstrapBudget = $defaults['budgets']['process'] ?? null;
            if (!is_int($bootstrapBudget) && !is_float($bootstrapBudget)) {
                throw new \RuntimeException('The installed controller has no numeric bootstrap process budget.');
            }
            $requestedBudget = $environment['BAANDER_TEST_TIMEOUT'] ?? null;
            if (is_string($requestedBudget) && is_numeric($requestedBudget) && is_finite((float) $requestedBudget) && (float) $requestedBudget > 0) {
                $bootstrapBudget = min($bootstrapBudget, (float) $requestedBudget);
            }
            $runner = self::executor($bootstrapBudget, $environment);
            $command = $options['command'];
            if ($command === 'host-setup') {
                $worktree = $runner->run(new ProcessSpec(['git', 'rev-parse', '--show-toplevel'], cwd: getcwd(), processGroup: true), new CompletionPolicy(null));
                if ($worktree->exitCode === 0) {
                    self::validateStateRoot($store, trim($worktree->stdout));
                }
                $root = $worktree->exitCode === 0 ? trim($worktree->stdout) : getcwd();
                $local = LocalConfiguration::load($runner, $root, $environment);
                $configuration = self::configuration($options, $environment, $local);
                $runner = self::executor($configuration->budgets->seconds('backend'), $environment);
                $host = new HostSetup($store, $runner);
                if ($options['share-path'] !== []) {
                    $host->sharePaths($options['share-path']);
                }
                echo 'Host setup instructions: ', $host->instructions(), "/README.md\n";
                if ($options['inspect']) {
                    echo json_encode($host->inspect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
                }
                if ($options['install-trust']) {
                    $host->certificates(installTrust: true);
                }
                return 0;
            }
            if ($command === 'update' && $options['automatic']) {
                if ($options['instance'] !== 'persistent') {
                    throw new WorkflowError('Automatic updates require the persistent instance.');
                }
                $instance = $store->load('persistent');
                if ($instance === null) {
                    throw new WorkflowError('Configure the persistent development instance first.');
                }
                if (!$store->enabled('persistent')) {
                    return 0;
                }
                if (!isset($instance['tooling'])) {
                    throw new WorkflowError('Run up to capture the persistent instance preparation settings before enabling automatic updates.');
                }
                $configuration = ToolingConfiguration::renew($instance['tooling']);
                $runner = self::executor($configuration->budgets->seconds('backend'), $environment);
                $handover = new ReleaseHandover($store, $runner);
                try {
                    self::updater($store, $runner, $environment, $configuration, handover: $handover)->update('persistent', automatic: true);
                } finally {
                    $accepted = $handover->accepted;
                }
                return 0;
            }
            if ($command === ReleaseHandover::COMMAND) {
                $instance = ReleaseHandover::accept($store, $options['instance'] ?? '', $options['handover'] ?? '');
                $configuration = ToolingConfiguration::renew($instance['tooling'] ?? throw new WorkflowError('Capture new preparation settings with up before building a release.'));
                $runner = self::executor($configuration->budgets->seconds('backend'), $environment);
                new Updater($store, $runner, $configuration, $environment, notice: self::notice(...))->carryOut($instance);
                return 0;
            }
            [$root, $repository] = self::repositoryContext($runner, getcwd());
            $configuration = null;
            $local = [];
            if (!in_array($command, ['status', 'down', 'remove', 'reset', 'recover', 'url'], true)) {
                $local = LocalConfiguration::load($runner, $root, $environment);
                $configuration = self::configuration($options, $environment, $local);
                $runner = self::executor($configuration->budgets->seconds('backend'), $environment);
            }
            if ($command === 'up') {
                if (!is_file($store->root . '/gateway/tls/cert.pem')) {
                    throw new WorkflowError('Complete make dev-host-setup and certificate trust setup before starting an instance.');
                }
                $instance = self::configure($store, $runner, $root, $repository, $options, $environment, $configuration, $local);
                self::enableSupervisor($store, $runner, $instance);
                self::updater($store, $runner, $environment, $configuration)->update($instance['id'], retry: true, workersRemoved: $options['workers-removed']);
                $url = self::readyUrl($store->load($instance['id']));
                echo 'Ready: ', $url, "\n";
                return 0;
            }
            $instance = $store->resolveInstance($root, $repository, $options['instance']);
            if (in_array($command, ['status', 'recover'], true)) {
                $savedBudgets = $instance['prepared_release']['effective']['budgets'] ?? $instance['release']['effective']['budgets'] ?? [];
                if ($savedBudgets !== []) {
                    $runner = self::executor($savedBudgets['backend'] ?? $savedBudgets['process'] ?? 120.0, $environment);
                }
            }
            if ($command === 'status') {
                self::status($store, $runner, $instance, $options['json']);
                return 0;
            }
            if ($command === 'url') {
                if ($instance['kind'] !== 'preview' || $instance['phase'] !== 'ready') {
                    throw new WorkflowError("Browser verification requires this worktree's ready isolated preview.");
                }
                echo 'https://', $instance['hostname'], "\n";
                return 0;
            }
            if ($command === 'down') {
                $runner = self::executor(Updater::cleanupBudget($instance), $environment, ignoreCancellation: true);
                if ($instance['kind'] === 'persistent') {
                    new Supervisor($store, $runner)->disable();
                }
                new Updater($store, $runner, environment: $environment, drainSeconds: $bootstrapBudget, notice: self::notice(...))->down($instance['id'], $options['workers-removed']);
                return 0;
            }
            if ($command === 'remove') {
                $runner = self::executor(Updater::cleanupBudget($instance), $environment, ignoreCancellation: true);
                new Updater($store, $runner, environment: $environment, drainSeconds: $bootstrapBudget, notice: self::notice(...))->remove($instance['id']);
                echo 'Removed: https://', $instance['hostname'], " and its data\n";
                return 0;
            }
            if ($command === 'reset') {
                if (!$options['delete-data']) {
                    throw new WorkflowError('A reset deletes the database, the queues and every generated file of https://' . $instance['hostname'] . '. Add --delete-data to confirm it.');
                }
                $runner = self::executor(Updater::cleanupBudget($instance), $environment, ignoreCancellation: true);
                if ($instance['kind'] === 'persistent') {
                    new Supervisor($store, $runner)->disable();
                }
                new Updater($store, $runner, environment: $environment, drainSeconds: $bootstrapBudget, notice: self::notice(...))->reset($instance['id']);
                echo 'Reset: https://', $instance['hostname'], " starts empty at its next up\n";
                return 0;
            }
            if ($command === 'update') {
                self::updater($store, $runner, $environment, $configuration)->update($instance['id'], retry: $options['retry'] || $options['workers-removed'], workersRemoved: $options['workers-removed']);
                return 0;
            }
            if ($command === 'recover') {
                self::updater($store, $runner, $environment, drainSeconds: $bootstrapBudget)->recover($instance['id'], $options['workers-removed']);
                return 0;
            }
            if ($command === 'restart') {
                $updater = self::updater($store, $runner, $environment, $configuration);
                $updater->down($instance['id']);
                self::enableSupervisor($store, $runner, $instance);
                $updater->update($instance['id'], retry: true);
                return 0;
            }
            if ($command === 'logs') {
                $docker = new CapturedConnections($runner, ProcessEnvironment::clean($environment))->client($instance['docker']);
                $docker->validateIdentity();
                return $docker->compose(
                    $instance['project'],
                    $instance['compose_file'],
                    ['logs', '--tail', '100', ...($options['follow'] ? ['--follow'] : []), $options['service']],
                    timeout: null,
                    check: false,
                    interactive: true,
                )->exitCode;
            }
            $lock = $store->lock($instance['id']);
            try {
                $instance = $store->load($instance['id']);
                if ($instance === null || $instance['phase'] !== 'ready') {
                    throw new WorkflowError('The instance is not ready for commands; inspect its status.');
                }
                $docker = new CapturedConnections($runner, ProcessEnvironment::clean($environment))->client($instance['docker']);
                $docker->validateIdentity();
                $values = [
                    'exec',
                    ...(stream_isatty(STDIN) ? [] : ['-T']),
                    ...($options['user'] === null ? [] : ['--user', $options['user']]),
                    $options['service'],
                    ...self::execCommand($options, $environment),
                ];
                return $docker->compose($instance['project'], $instance['compose_file'], $values, timeout: null, check: false, interactive: true)->exitCode;
            } finally {
                $lock->release();
            }
        } catch (\RuntimeException|\InvalidArgumentException|\JsonException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            // A refusal and the failure of a command are results; an error that no step foresaw is a fault.
            $faulty = Updater::faulty($error);
            return $error instanceof CommandFailure ? $error->getCode() : ($error->getCode() >= 1 && $error->getCode() <= 255 ? $error->getCode() : 1);
        }
    }

    /**
     * The updater of a command that decides which release starts. The persistent instance's releases
     * start with the controller code of their own source, a preview with that of its worktree.
     *
     * @param array<string,string> $environment
     */
    private static function updater(InstanceStateStore $store, CommandExecutor $runner, array $environment, ?ToolingConfiguration $configuration = null, ?float $drainSeconds = null, ?ReleaseHandover $handover = null): Updater
    {
        return new Updater($store, $runner, $configuration, $environment, $drainSeconds, self::notice(...), $handover ?? new ReleaseHandover($store, $runner));
    }

    /** For the person at the terminal, or for the journal of the automatic update's service. */
    private static function notice(string $line): void
    {
        fwrite(STDERR, $line . "\n");
    }

    /** @param array<string,mixed> $options
     * @param array<string,string> $environment
     * @param array<string,mixed> $local
     */
    private static function configuration(array $options, array $environment, array $local): ToolingConfiguration
    {
        $dockerFlags = [];
        foreach (['context', 'host', 'executable'] as $key) {
            if (($options['docker-' . $key] ?? null) !== null) {
                $dockerFlags[$key] = $options['docker-' . $key];
            }
        }
        return ToolingConfiguration::resolve(
            flags: $dockerFlags === [] ? [] : ['docker' => $dockerFlags],
            environment: $environment,
            local: $local['tooling'] ?? [],
        );
    }

    /** @param array<string,string> $environment */
    private static function executor(float $seconds, array $environment, bool $ignoreCancellation = false): EngineExecutor
    {
        return new EngineExecutor(
            ExecutionContext::bounded($seconds, ProcessEnvironment::clean($environment), ignoreCancellation: $ignoreCancellation),
        );
    }

    /** @param array<string,mixed> $instance */
    private static function enableSupervisor(InstanceStateStore $store, CommandExecutor $runner, array $instance): void
    {
        if ($instance['kind'] !== 'persistent') {
            return;
        }
        $lock = $store->lock('persistent');
        try {
            new Supervisor($store, $runner)->enable();
        } finally {
            $lock->release();
        }
    }

    /** @param array<string,mixed> $instance */
    private static function status(InstanceStateStore $store, CommandExecutor $runner, array $instance, bool $json): void
    {
        if (array_key_exists('version', $instance) && $instance['version'] !== 1) {
            echo json_encode($instance, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
            return;
        }
        $data = [];
        foreach ([
            'id',
            'hostname',
            'phase',
            'running_revision',
            'detected_revision',
            'target_revision',
            'failed_revision',
            'last_ready_revision',
            'worker_snapshot',
            'readiness',
            'failure',
            'failure_cause',
            'automatic_recovery',
            'last_repair',
            'missing_images',
        ] as $key) {
            $data[$key] = $instance[$key] ?? null;
        }
        $data['operation'] = $store->operation($instance['id']);
        $data['updater_enabled'] = $store->enabled($instance['id']);
        if ($instance['kind'] === 'persistent') {
            $data['updater_revision'] = new ControllerPayload($store->root)->selectedRevision();
        }
        if ($instance['kind'] === 'preview') {
            try {
                $data['worker_snapshot_current'] = Source::snapshotWorktree($runner, $instance['worktree'], null) === ($instance['worker_snapshot'] ?? null);
            } catch (\RuntimeException $error) {
                if ($error instanceof CommandFailure && ($error->getCode() === 124 || $error->result?->cancelled || $error->result?->signal !== null)) {
                    throw $error;
                }
                $data['worker_snapshot_current'] = 'unavailable';
            }
        }
        if ($json) {
            ksort($data);
            echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        } else {
            foreach ($data as $key => $value) {
                echo $key, ': ', match (true) {
                    $value === null => 'unknown', $value === true => 'True', $value === false => 'False',
                    is_array($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), default => $value,
                }, "\n";
            }
        }
    }
}
