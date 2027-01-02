<?php

declare(strict_types=1);

namespace Baander\Deployment\Workers;

use Baander\Core\EnvironmentVariable;
use Baander\Core\MediaFolders;
use Baander\Core\WorkerReadinessFile;
use Baander\Configuration\ApplicationLayout;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\EndedContainer;
use Baander\Containers\Docker\Target;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\ProcessResult;
use Baander\Containers\Resources\DisposableContainer;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Deployment\Profiles\ContainerMeasurement;

class Lifecycle
{
    private const int RECONCILE_ATTEMPTS = 3;
    /**
     * After this time the operator's container is killed and its outcome stays unknown. The command
     * inside ends earlier, at App\Shared\Infrastructure\Worker\DeploymentTimeBudget.
     */
    public const float OPERATOR_SECONDS = 240.0;
    /** Room the readiness deadline leaves for the operator run that reports a pair that never settled. */
    public const float READINESS_RUN_SECONDS = 10.0;

    /** @param array<string,string> $environment */
    public function __construct(private readonly StateStore $store, private readonly CommandExecutor $runner, private readonly array $environment) {}

    /** @param array<string,mixed>|null $record */
    public function prepare(?array &$record, Configuration $configuration): void
    {
        if ($record && ($record['phase'] ?? null) !== 'retired') {
            throw new \RuntimeException('Retire the saved worker deployment before creating a fresh boot.');
        }
        if ($record !== null) {
            $this->cleanupControllerTag($record);
        }
        $docker = new Client($this->runner, Target::fromArray($configuration->target), $this->environment);
        KillOrder::assertApplicable($docker->validateIdentity());
        $endpoint = $docker->target->endpoint;
        if (!str_starts_with($endpoint, 'unix://')) {
            throw new \RuntimeException('The local worker controller requires a daemon-visible Unix socket.');
        }
        $boot = bin2hex(random_bytes(16));
        $directory = $this->store->directory() . '/' . $boot;
        PrivateDirectory::prepare($directory);
        $home = $configuration->layout->root;
        $cleanupSeconds = $configuration->cleanupSeconds;
        $environment = $configuration->runtimeEnvironment;
        $sharedVolumes = array_column($configuration->mediaMounts, 'volume') |> array_unique(...) |> array_values(...);
        if ($configuration->logVolume !== null) {
            $sharedVolumes[] = $configuration->logVolume;
        }
        if ($configuration->kernelCacheVolume !== null) {
            $sharedVolumes[] = $configuration->kernelCacheVolume;
        }
        $ipc = $configuration->namespace . '-ipc-' . $boot;
        $manifest = [
            'version' => 9,
            'sourceMountPolicy' => $configuration->sourceMountPolicy,
            'namespace' => $configuration->namespace,
            'bootId' => $boot,
            'daemonId' => $docker->target->daemonId,
            'imageId' => $configuration->workerImage,
            'network' => $configuration->network,
            'dockerBinary' => '/usr/local/bin/docker',
            'dockerEndpoint' => 'unix:///var/run/docker.sock',
            'autoscaling' => $configuration->profile->autoscaling,
            'deploymentProfile' => $configuration->profile->deployment,
            'deviceGroup' => $configuration->deviceGroup(),
            'scheduledConsoleMiB' => $configuration->profile->scheduledConsoleMiB,
            'ipcVolume' => $ipc,
            'mediaMounts' => $configuration->mediaMounts,
            'logVolume' => $configuration->logVolume,
            'kernelCacheVolume' => $configuration->kernelCacheVolume,
        ];
        $credentials = [
            'controllerDatabaseUrl' => $environment[EnvironmentVariable::DATABASE_URL],
            'runtimeEnvironment' => $environment,
        ];
        foreach ([$manifest, $credentials] as $document) {
            if (strlen(json_encode(
                $document,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . "\n") > 8192) {
                throw new \RuntimeException('Worker operator input exceeds its bounded file size.');
            }
        }
        $validation = [
            '-i',
            '--network',
            'none',
            '--cgroupns',
            'private',
            '--user',
            'www-data',
            '--cap-drop',
            'ALL',
            '--security-opt',
            'no-new-privileges',
            '--entrypoint',
            'php',
            ...self::sourceMountArguments($manifest),
        ];
        $measurement = $this->operatorMeasurement(['directory' => $directory, 'namespace' => $configuration->namespace, 'boot_id' => $boot], 'prepare', $configuration->operatorImage);
        $validator = <<<'CODE'
try {
require $argv[1] . '/vendor/autoload.php';
$input = stream_get_contents(STDIN, 32769);
if ($input === false || strlen($input) > 32768) { exit(1); }
$document = json_decode($input, true, 16, JSON_THROW_ON_ERROR);
$manifest = \App\Shared\Infrastructure\Worker\DeploymentOperatorManifest::fromJson(json_encode($document['manifest'], JSON_THROW_ON_ERROR), $argv[1]);
$environment = new \App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment($document['environment']);
foreach (\App\Shared\Application\DTO\DeploymentUnit::cases() as $unit) { $manifest->recipe($unit, $environment); }
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getFile() . ':' . $error->getLine() . "\n");
    exit(1);
}
CODE;
        $validator = $measurement['bootstrap'] . "\n" . $validator;
        $payload = json_encode(
            ['manifest' => $manifest, 'environment' => $environment],
            JSON_THROW_ON_ERROR,
        );
        if (strlen($payload) > 32768) {
            throw new \RuntimeException('Worker operator input exceeds its bounded transfer size.');
        }
        $result = DisposableContainer::run($docker, $directory . '/validation-resources.json', [...$validation, $configuration->operatorImage, '-r', $validator, $home], $this->environment, $cleanupSeconds, input: $payload, check: false, onCompletion: $measurement['onCompletion']);
        if ($result->exitCode !== 0) {
            $log = $directory . '/validation.log';
            $recorded = $this->writeDiagnostic($log, $result, json_encode($credentials, JSON_THROW_ON_ERROR));
            throw new \RuntimeException('Worker validation failed' . ($recorded ? '; inspect ' . $log . '.' : '.'));
        }
        AtomicFile::writeJson($directory . '/manifest.json', $manifest);
        AtomicFile::writeJson($directory . '/credentials.json', $credentials);
        $record = [
            'namespace' => $configuration->namespace,
            'network' => $configuration->network,
            'target' => $configuration->target,
            'directory' => $directory,
            'operator_image' => $configuration->operatorImage,
            'controller_tag' => 'baander-worker-controller:' . $configuration->namespace . '-' . $boot,
            'controller_tag_cleaned' => false,
            'held_controller_tags' => $record['held_controller_tags'] ?? [],
            'layout' => $configuration->layout->toArray(),
            'socket' => substr($endpoint, strlen('unix://')),
            'phase' => 'preparing',
            'boot_id' => $boot,
            'ipc_volume' => $ipc,
            'cleanup_budget' => $cleanupSeconds,
            'preparation' => [
                'version' => 1,
                'manifest' => hash_file('sha256', $directory . '/manifest.json'),
                'credentials' => hash_file('sha256', $directory . '/credentials.json'),
                'worker_image' => $configuration->workerImage,
            ],
        ];
        $this->store->save($record);
        foreach ($sharedVolumes as $name) {
            $docker->run(['volume', 'create', ...$configuration->labelArguments(), $name]);
        }
        // The IPC store is per-boot ephemeral by design - heartbeats, samples, one socket, a
        // ledger - so it lives on a tmpfs-backed volume: shared by both units, bounded at 16 MB,
        // and never written to the host disk. Media and log volumes above hold real data and stay.
        // Docker mounts it empty, root-owned with mode 1777, for the first container that uses it;
        // each boot keeps its files in a directory of its own with mode 0700.
        new ResourceLedger($directory . '/ipc-resources.json', $docker, $this->environment)->create(
            ResourceKind::Volume,
            $ipc,
            [...$configuration->labelArguments(), '--opt', 'type=tmpfs', '--opt', 'device=tmpfs', '--opt', 'o=size=16m'],
        );
        $docker->run([
            'image',
            'tag',
            $configuration->operatorImage,
            $record['controller_tag'],
        ]);
        $this->phase($record, 'prepared');
    }

    /** @param array<string,mixed> $manifest
     * @return list<string>
     */
    public static function sourceMountArguments(array $manifest): array
    {
        // A production controller is itself a container and does not see the folders of the host.
        $visible = ($manifest['sourceMountPolicy'] ?? null) !== 'production';
        $arguments = [];
        foreach ($manifest['mediaMounts'] as $media) {
            if ($media['role'] !== 'source' || !isset($media['source'])) {
                continue;
            }
            $source = $media['source'];
            if ($visible && (!is_dir($source) || realpath($source) !== $source)) {
                throw new \RuntimeException('The recorded source directory changed; reconcile the saved worker deployment.');
            }
            if (str_contains($source, ',')) {
                throw new \RuntimeException('Docker mount paths cannot contain commas.');
            }
            array_push($arguments, '--mount', MediaFolders::mountArgument($source, $source));
        }
        return $arguments;
    }

    /** Empty helper-only directories preserve historical retirement checks without exposing source data.
     * @param array<string,mixed> $manifest
     * @return list<string>
     */
    public static function retirementMountArguments(array $manifest, string $applicationRoot): array
    {
        $sources = [];
        foreach ($manifest['mediaMounts'] ?? [] as $mount) {
            if (!isset($mount['source'])) {
                continue;
            }
            $source = $mount['source'];
            if (($mount['role'] ?? null) !== 'source' || ($mount['readOnly'] ?? null) !== true || !is_string($source)) {
                throw new \RuntimeException('Retirement source declarations require saved read-only directory paths.');
            }
            $problem = MediaFolders::mountProblem($source, $applicationRoot);
            if ($problem !== null) {
                throw new \RuntimeException('Retirement cannot place a stand-in for a saved source: ' . $problem);
            }
            $sources[$source] = true;
        }
        $paths = array_keys($sources);
        sort($paths, SORT_STRING);
        $arguments = [];
        foreach ($paths as $source) {
            if (array_any($paths, static fn(string $other): bool => str_starts_with($other, $source . '/'))) {
                continue;
            }
            array_push($arguments, '--tmpfs', $source . ':ro,noexec,nosuid,nodev,size=1m,mode=0555');
        }
        return $arguments;
    }

    /** @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    public function invoke(array $record, string $action): array
    {
        if ($action === 'create' && isset($record['preparation'])) {
            $saved = $this->store->load() ?? [];
            if (($saved['phase'] ?? null) !== 'create_unconfirmed' || ($saved['boot_id'] ?? null) !== $record['boot_id']) {
                throw new \RuntimeException('Worker admission requires durable creation intent for this boot.');
            }
        }
        $docker = $this->docker($record['target']);
        // The trusted controller needs read access to retained Composer trees owned by www-data.
        // Preserve the daemon socket's existing SELinux label.
        $arguments = [
            '-i',
            '--network',
            $record['network'],
            '--cgroupns',
            'private',
            '--user',
            '0',
            '--cap-drop',
            'ALL',
            '--cap-add',
            'DAC_READ_SEARCH',
            '--security-opt',
            'no-new-privileges',
            '--security-opt',
            'label=disable',
            '--entrypoint',
            '/bin/sh',
            '--mount',
            'type=bind,src=' . $record['socket'] . ',dst=/var/run/docker.sock',
            '--tmpfs',
            '/operator:rw,noexec,nosuid,size=1m,mode=0700',
            '--tmpfs',
            '/tmp:rw,noexec,nosuid,nodev,size=16m,mode=0700',
        ];
        $documents = [];
        foreach (['manifest', 'credentials'] as $name) {
            $contents = @file_get_contents($record['directory'] . '/' . $name . '.json', length: 8193);
            if ($contents === false) {
                throw new \RuntimeException('Worker operator inputs are missing or unreadable; preserve the saved ownership record.');
            }
            if (strlen($contents) > 8192) {
                throw new \RuntimeException('Worker operator input exceeds its bounded file size.');
            }
            $documents[$name] = $contents;
        }
        $manifest = json_decode($documents['manifest'], true, flags: JSON_THROW_ON_ERROR);
        if (in_array($action, ['status', 'recover', 'recover-removed'], true)) {
            $layout = $record['layout'] ?? null;
            if ($layout === null) {
                $image = json_decode($docker->run(['image', 'inspect', $record['operator_image']])->stdout, true, flags: JSON_THROW_ON_ERROR)[0] ?? null;
                $root = $image['Config']['WorkingDir'] ?? null;
                if (!is_string($root) || !in_array('APP_HOME=' . $root, $image['Config']['Env'] ?? [], true)
                    || ($image['Id'] ?? null) !== $record['operator_image']) {
                    throw new \RuntimeException('Cannot establish the saved operator image runtime paths for retirement. Preserve its ownership record.');
                }
                $layout = ['version' => 1, 'root' => $root];
            }
            array_push($arguments, '--read-only', ...self::retirementMountArguments($manifest, ApplicationLayout::fromArray($layout)->root));
        } else {
            array_push($arguments, ...self::sourceMountArguments($manifest));
        }
        if (($manifest['logVolume'] ?? null) !== null) {
            array_push($arguments, '--cap-add', 'DAC_OVERRIDE', '--mount', 'type=volume,src=' . $manifest['logVolume'] . ',dst=/var/log/baander,volume-nocopy');
        }
        $measurement = $this->operatorMeasurement($record, $action, $record['operator_image']);
        $decoder = <<<'CODE'
try {
$input = stream_get_contents(STDIN, 32769);
if ($input === false || strlen($input) > 32768) { exit(1); }
$documents = json_decode($input, true, 4, JSON_THROW_ON_ERROR);
if (!is_array($documents) || array_keys($documents) !== ['manifest', 'credentials']) { exit(1); }
umask(0077);
foreach ($documents as $name => $contents) {
    if (!is_string($contents) || strlen($contents) > 8192) { exit(1); }
    $file = fopen('/operator/' . $name . '.json', 'xb');
    if ($file === false || fwrite($file, $contents) !== strlen($contents) || !fclose($file)) { exit(1); }
}
} catch (Throwable) { exit(1); }
CODE;
        $bootstrap = "<?php\n" . $measurement['bootstrap'] . "\n";
        $decoder .= "\nif (file_put_contents('/operator/measurement.php', base64_decode(" . var_export(base64_encode($bootstrap), true) . ")) === false) { exit(1); }\n";
        array_push(
            $arguments,
            $record['operator_image'],
            '-ec',
            'php -r ' . escapeshellarg($decoder) . '; exec php -d auto_prepend_file=/operator/measurement.php "${APP_HOME:?}/bin/worker-deployment.php" "$1" /operator/manifest.json /operator/credentials.json',
            'worker-controller',
            $action,
        );
        $payload = json_encode(
            $documents,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        if (strlen($payload) > 32768) {
            throw new \RuntimeException('Worker operator input exceeds its bounded transfer size.');
        }
        $result = DisposableContainer::run($docker, $record['directory'] . '/operator-' . hash('xxh128', $action) . '-resources.json', $arguments, $this->environment, $record['cleanup_budget'] ?? 120.0, input: $payload, timeout: self::OPERATOR_SECONDS, check: false, onCompletion: $measurement['onCompletion']);
        try {
            $response = ($result->stdout
                |> (static fn(string $output): mixed => json_decode($output, true, flags: JSON_THROW_ON_ERROR)));
            if (
                $result->exitCode !== 0
                || !is_array($response)
                || ($response['success'] ?? null) !== true
                || ($response['action'] ?? null) !== $action
                || !is_array($response['result'] ?? null)
            ) {
                throw new \RuntimeException('Unconfirmed operator result', $result->exitCode);
            }
            return $response['result'];
        } catch (\Throwable $error) {
            $log = $record['directory'] . '/operator-' . hash('xxh128', $action) . '.log';
            $recorded = $this->writeDiagnostic($log, $result, $documents['credentials']);
            throw new OperatorOutcomeUnconfirmed(
                'Worker ' . $action . ' was not confirmed; inspect ' . ($recorded ? $log : 'status') . ' and use explicit recovery.',
                previous: $error,
            );
        }
    }

    /** @param array<string,mixed> $context
     * @return array{bootstrap:string,onCompletion:\Closure,path:string}
     */
    private function operatorMeasurement(array $context, string $action, string $image): array
    {
        $context['directory'] .= '/operator-measurements';
        return ContainerMeasurement::prepare($context, $action, $image);
    }

    /** @param array<string,mixed> $target */
    private function docker(array $target): Client
    {
        $docker = new Client($this->runner, Target::fromArray($target), $this->environment);
        $docker->validateIdentity();
        return $docker;
    }

    /** @param array<string,mixed> $manifest */
    private function bootContainers(Client $docker, array $manifest): string
    {
        return trim($docker->run([
            'ps',
            '-aq',
            '--filter',
            'label=app.baander.worker.namespace=' . $manifest['namespace'],
            '--filter',
            'label=app.baander.worker.boot-id=' . $manifest['bootId'],
        ])->stdout);
    }

    private function writeDiagnostic(string $path, ProcessResult $result, string $credentials): bool
    {
        try {
            $document = json_decode($credentials, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($document)) {
                return false;
            }
            $values = [];
            array_walk_recursive($document, static function (mixed $value) use (&$values): void {
                if (is_string($value) && $value !== '') {
                    $values[] = $value;
                    $values[] = substr(json_encode($value, JSON_THROW_ON_ERROR), 1, -1);
                }
            });
            $redactions = array_fill_keys($values, '[redacted]');
            $streams = array_map(static fn(string $stream): string => substr(strtr($stream, $redactions), 0, 32700), [$result->stdout, $result->stderr]);
            AtomicFile::write($path, 'Exit status: ' . $result->exitCode . "\nStdout:\n" . $streams[0] . "\nStderr:\n" . $streams[1]);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string,mixed> $record */
    public function running(?array $record): bool
    {
        if (!$record) {
            return false;
        }
        $manifest = $this->savedManifest($record);
        $containers = $this->unitContainers($this->docker($record['target']), $manifest);
        $running = true;
        foreach ($containers as $container) {
            $state = $container['State']['Running'];
            if (!is_bool($state)) {
                throw new \RuntimeException('Worker container state was not confirmed.');
            }
            $running = $running && $state;
        }
        return count($containers) === 2 && $running;
    }

    /**
     * How each unit that does not run ended, with the reason that its supervisor printed last.
     * Docker forgets both with the container, which the boot's retirement removes.
     *
     * @param array<string,mixed>|null $record
     * @return array<string,string>
     */
    public function endings(?array $record): array
    {
        if (!$record) {
            return ['control' => EndedContainer::describe(null), 'execution' => EndedContainer::describe(null)];
        }
        $docker = $this->docker($record['target']);
        $containers = $this->unitContainers($docker, $this->savedManifest($record));
        $endings = [];
        foreach (['control', 'execution'] as $unit) {
            $container = $containers[$unit] ?? null;
            if (($container['State']['Running'] ?? null) !== true) {
                $endings[$unit] = EndedContainer::describe($container) . ($container === null ? '' : self::statedReason($docker, $container['Id']));
            }
        }
        return $endings;
    }

    /** A unit says it when it starts to drain and again at its end, which a drain that was cut short does not reach. */
    private static function statedReason(Client $docker, string $container): string
    {
        $output = $docker->run(['logs', '--tail', '100', $container], timeout: 30, check: false)->stdout;
        $line = explode("\n", $output)
            |> (static fn(array $lines): array => array_filter($lines, static fn(string $line): bool => preg_match('/"worker_supervisor_(?:draining|stopped)"/', $line) === 1))
            |> array_last(...);
        $cause = $line === null ? null : json_decode($line, true)['cause'] ?? null;
        return $cause === null ? '' : ', ' . json_encode($cause, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private function savedManifest(array $record): array
    {
        $manifest = AtomicFile::readJson($record['directory'] . '/manifest.json');
        if ($manifest['namespace'] !== $record['namespace'] || $manifest['bootId'] !== $record['boot_id']) {
            throw new \RuntimeException('Worker observation identity differs from the saved manifest.');
        }
        return $manifest;
    }

    /**
     * The boot's unit containers by the role their labels name, as Docker inspects them.
     *
     * @param array<string,mixed> $manifest
     * @return array<string,array<string,mixed>>
     */
    private function unitContainers(Client $docker, array $manifest): array
    {
        $output = ($docker->run([
            'ps',
            '--all',
            '--quiet',
            '--no-trunc',
            '--filter',
            'label=app.baander.worker.namespace=' . $manifest['namespace'],
            '--filter',
            'label=app.baander.worker.boot-id=' . $manifest['bootId'],
        ])->stdout
            |> trim(...));
        if ($output === '') {
            return [];
        }
        $identifiers = preg_split('/\s+/', $output);
        $containers = ($docker->run(['inspect', ...$identifiers])->stdout
            |> (static fn(string $output): mixed => json_decode($output, true, flags: JSON_THROW_ON_ERROR)));
        $observed = [];
        foreach ($containers as $container) {
            $labels = $container['Config']['Labels'];
            $role = $labels['app.baander.worker.role'] ?? null;
            if (
                ($labels['app.baander.worker.namespace'] ?? null) !== $manifest['namespace']
                || ($labels['app.baander.worker.boot-id'] ?? null) !== $manifest['bootId']
                || !in_array($role, ['control', 'execution'], true)
                || isset($observed[$role])
                || $container['Image'] !== $manifest['imageId']
            ) {
                throw new \RuntimeException('Worker observation does not identify the recorded boot pair.');
            }
            $observed[$role] = $container;
        }
        return $observed;
    }

    /** @param array<string,mixed> $record */
    public function phase(array &$record, string $phase): void
    {
        $record['phase'] = $phase;
        $this->store->save($record);
    }

    /** @param array<string,mixed> $record */
    public function start(array &$record): void
    {
        if (($record['phase'] ?? 'prepared') !== 'prepared') {
            throw new \RuntimeException('Worker lifecycle was already attempted; reconcile or recover the saved boot.');
        }
        $this->phase($record, 'create_unconfirmed');
        $this->invoke($record, 'create');
        $this->phase($record, 'start_unconfirmed');
        $this->invoke($record, 'start');
        $this->phase($record, 'started');
    }

    /**
     * Waits until both supervisors' readiness records read ready, then runs the operator's
     * readiness check on the pair. When the check rejects while both records read ready, each
     * later pass reads the records again and, if both still read ready, runs the check again.
     * Once the deadline leaves room for only one more operator run, that run starts whatever the
     * records say and its verdict stands, so a pair that never settles still fails with the
     * operator's verdict and diagnostic. An interrupt or a timeout ends the wait at once.
     *
     * @param array<string,mixed> $record
     */
    public function ready(array &$record, float $timeout = 90): void
    {
        $deadline = hrtime(true) / 1e9 + $timeout;
        $settled = $this->readinessRecords($record);
        while (true) {
            $final = hrtime(true) / 1e9 >= $deadline - self::READINESS_RUN_SECONDS;
            if ($final || $settled()) {
                try {
                    $result = $this->invoke($record, 'readiness');
                    if (($result['readiness'] ?? null) !== 'ready') {
                        throw new \RuntimeException('Worker readiness was not confirmed.');
                    }
                    $this->phase($record, 'ready');
                    return;
                } catch (\RuntimeException $error) {
                    if (self::interrupted($error) || $final || hrtime(true) / 1e9 >= $deadline) {
                        throw $error;
                    }
                }
            }
            $this->readinessDelay();
        }
    }

    /**
     * Whether a failure stops the wait instead of counting as a failed check: the executor's
     * refusal to start a command once a signal arrived or its budget ran out, which carries no
     * result, or a command the executor timed out or cancelled or that a signal ended. A
     * command's own exit status, at any value, is a failed check.
     */
    private static function interrupted(\Throwable $error): bool
    {
        if (!$error instanceof CommandFailure) {
            return false;
        }
        $result = $error->result;
        return $result === null
            ? $error->getCode() === 124 || $error->getCode() >= 128
            : $result->timedOut || $result->cancelled || $result->signal !== null;
    }

    /**
     * Whether both units' readiness records name this boot's units and read ready. Each read is a
     * `docker container cp` of the record, which starts no process in a unit, through the same
     * archive reader as the operator's readiness check, which validates the records in full.
     *
     * @param array<string,mixed> $record
     * @return \Closure(): bool
     */
    private function readinessRecords(array $record): \Closure
    {
        $docker = null;
        $containers = [];
        return function () use ($record, &$docker, &$containers): bool {
            try {
                $manifest = $this->savedManifest($record);
                $docker ??= $this->docker($record['target']);
                if (count($containers) !== 2) {
                    $containers = $this->unitContainers($docker, $manifest);
                }
                $ready = count($containers) === 2;
                foreach ($containers as $unit => $container) {
                    $path = WorkerReadinessFile::path(WorkerReadinessFile::IPC_DIRECTORY, $manifest['bootId'], $unit);
                    $read = $docker->run(['container', 'cp', $container['Id'] . ':' . $path, '-'], timeout: 10, check: false);
                    $ready = $ready && $read->exitCode === 0 && self::readyRecord($read->stdout, $manifest, $unit);
                }
                return $ready;
            } catch (\Throwable $error) {
                if (self::interrupted($error)) {
                    throw $error;
                }
                // An unreadable record is not ready yet; the operator run at the deadline reports why.
                return false;
            }
        };
    }

    /** @param array<string,mixed> $manifest */
    private static function readyRecord(string $archive, array $manifest, string $unit): bool
    {
        $value = json_decode(WorkerReadinessFile::fromArchive($archive, $unit), true, 4);
        return is_array($value) && ($value['namespace'] ?? null) === $manifest['namespace'] && ($value['bootId'] ?? null) === $manifest['bootId']
            && ($value['unit'] ?? null) === $unit && ($value['ready'] ?? null) === true;
    }

    protected function readinessDelay(): void
    {
        usleep(2_000_000);
    }

    /** @param array<string,mixed> $record */
    private function retireUnadmitted(array &$record): void
    {
        $proof = $record['preparation'];
        $directory = $record['directory'];
        if (($proof['version'] ?? null) !== 1
            || preg_match('/^[a-f0-9]{32}$/D', $record['boot_id']) !== 1
            || $record['ipc_volume'] !== $record['namespace'] . '-ipc-' . $record['boot_id']
            || $directory !== $this->store->directory() . '/' . $record['boot_id']) {
            throw new \RuntimeException('Worker preparation ownership is not verified; preserve its inputs.');
        }
        foreach (['manifest', 'credentials'] as $name) {
            $path = $directory . '/' . $name . '.json';
            PrivateDirectory::assertNoSymlinks($path);
            if (!is_file($path) || ($proof[$name] ?? null) !== hash_file('sha256', $path)) {
                throw new \RuntimeException('Worker preparation inputs changed; preserve its ownership record.');
            }
        }
        $manifest = AtomicFile::readJson($directory . '/manifest.json');
        if (($manifest['namespace'] ?? null) !== $record['namespace']
            || ($manifest['bootId'] ?? null) !== $record['boot_id']
            || ($manifest['daemonId'] ?? null) !== $record['target']['daemonId']
            || ($manifest['imageId'] ?? null) !== ($proof['worker_image'] ?? null)
            || ($manifest['ipcVolume'] ?? null) !== $record['ipc_volume']) {
            throw new \RuntimeException('Worker preparation identity differs from its verified inputs.');
        }
        $docker = $this->docker($record['target']);
        if ($this->bootContainers($docker, $manifest) !== '') {
            throw new \RuntimeException('Unadmitted worker containers require investigation before preparation cleanup.');
        }
        $this->cleanupIpc($record);
        $this->phase($record, 'retired');
        $this->cleanupControllerTag($record);
    }

    /**
     * Removes the operator containers of a run that was killed, such as an unfinished creation,
     * so that none of them acts on the boot while it retires.
     *
     * @param array<string,mixed> $record
     */
    private function endInterruptedOperators(array $record): void
    {
        $receipts = ResourceLedger::receipts($record['directory'], 'operator-');
        foreach ($receipts as $receipt) {
            if (!self::sameTarget(AtomicFile::readJson($receipt)['target'] ?? [], $record['target'])) {
                throw new \RuntimeException('Worker operator ownership differs from the saved Docker target.');
            }
        }
        ResourceLedger::recoverInterrupted($receipts, $this->environment, $record['cleanup_budget'] ?? 120.0);
    }

    /** @param array<string,mixed> $record */
    private function cleanupIpc(array $record): void
    {
        $path = $record['directory'] . '/ipc-resources.json';
        PrivateDirectory::assertNoSymlinks($path);
        if (!file_exists($path)) {
            return;
        }
        $receipt = AtomicFile::readJson($path);
        if (!self::sameTarget($receipt['target'] ?? [], $record['target'])) {
            throw new \RuntimeException('Worker IPC ownership differs from the saved Docker target.');
        }
        foreach ($receipt['resources'] as $resource) {
            if ($resource['kind'] !== 'volume' || $resource['name'] !== $record['ipc_volume']) {
                throw new \RuntimeException('Worker IPC receipt includes unrelated resources; preserve it for investigation.');
            }
        }
        $cleanup = ResourceLedger::recover($path, $this->environment, $record['cleanup_budget'] ?? 120.0);
        if (!$cleanup->successful()) {
            throw new \RuntimeException($cleanup->message());
        }
    }

    /**
     * Removes the boot's controller tag, and those of earlier boots that a container still held.
     *
     * Docker refuses to remove the last name of an image a container uses, as the log agent does
     * when it runs the operator image of an earlier start. Such a tag is no reason to keep the boot
     * from retiring or the next one from starting: it stays recorded, and the next cleanup tries it
     * again. Forcing the removal would delete the image of a stopped container.
     *
     * @param array<string,mixed> $record
     */
    private function cleanupControllerTag(array &$record): void
    {
        $held = $record['held_controller_tags'] ?? [];
        if (($record['controller_tag_cleaned'] ?? false) === true && $held === []) {
            return;
        }
        if (($record['controller_tag_cleaned'] ?? false) !== true) {
            $suffix = ($record['namespace'] ?? '') . '-' . ($record['boot_id'] ?? '');
            $tag = 'baander-worker-controller:' . $suffix;
            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/D', $suffix) !== 1
                || (isset($record['controller_tag']) && $record['controller_tag'] !== $tag)) {
                throw new \RuntimeException('Worker controller tag does not match the recorded boot.');
            }
            $record['controller_tag'] = $tag;
            $held[$tag] = $record['operator_image'];
        }
        $docker = $this->docker($record['target']);
        $record['held_controller_tags'] = array_filter(
            $held,
            fn(string $image, string $tag): bool => !$this->removeControllerTag($docker, $tag, $image),
            ARRAY_FILTER_USE_BOTH,
        );
        $record['controller_tag_cleaned'] = true;
        $this->store->save($record);
    }

    /** False when a container uses the image and the tag is its last name. */
    private function removeControllerTag(Client $docker, string $tag, string $operatorImage): bool
    {
        $image = $this->controllerImage($docker, $tag);
        if ($image === null) {
            return true;
        }
        if (($image['Id'] ?? null) !== $operatorImage) {
            throw new \RuntimeException('Worker controller tag no longer identifies the recorded operator image.');
        }
        $removal = $docker->run(['image', 'rm', $tag], check: false);
        if ($removal->exitCode !== 0) {
            $users = $docker->run(['container', 'ls', '--all', '--quiet', '--filter', 'ancestor=' . $operatorImage])->stdout;
            if (trim($users) === '') {
                throw new CommandFailure('Worker controller tag was not removed: ' . trim($removal->stderr), $removal->exitCode, $removal);
            }
            return false;
        }
        if ($this->controllerImage($docker, $tag) !== null) {
            throw new \RuntimeException('Worker controller tag remains after removal.');
        }
        return true;
    }

    /** @return array<string,mixed>|null null when the daemon holds no image of that name */
    private function controllerImage(Client $docker, string $tag): ?array
    {
        $result = $docker->run(['image', 'inspect', $tag], check: false);
        if ($result->exitCode !== 0) {
            if ($result->exitCode !== 1 || trim($result->stderr) !== 'Error response from daemon: No such image: ' . $tag) {
                throw new \RuntimeException('Worker controller tag absence was not confirmed.');
            }
            if (trim($docker->run(['image', 'ls', '--all', '--no-trunc', '--filter', 'reference=' . $tag, '--format', '{{.Repository}}:{{.Tag}}'])->stdout) !== '') {
                throw new \RuntimeException('Worker controller tag remains in the daemon image inventory.');
            }
            return null;
        }
        $images = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($images) || !array_is_list($images) || count($images) !== 1 || !is_array($images[0])) {
            throw new \RuntimeException('Worker controller tag identity was not confirmed.');
        }
        return $images[0];
    }

    /** @param array<string,mixed> $first
     * @param array<string,mixed> $second
     */
    private static function sameTarget(array $first, array $second): bool
    {
        $a = Target::fromArray($first);
        $b = Target::fromArray($second);
        $files = static function (array $items): array {
            $result = [];
            foreach ($items as $path => $digest) {
                $result[basename($path)] = $digest;
            }
            ksort($result);
            return $result;
        };
        return $a->executable === $b->executable && $a->endpoint === $b->endpoint && $a->daemonId === $b->daemonId
            && $files($a->files) === $files($b->files) && ($a->transportArguments[0] ?? null) === ($b->transportArguments[0] ?? null);
    }

    /**
     * Whether retiring this boot needs its operator image while the daemon no longer holds it.
     * A retired boot, or one that never reached admission, retires without the operator.
     *
     * @param array<string,mixed>|null $record
     */
    public function operatorLost(?array $record): bool
    {
        if ($record === null || self::settled($record)) {
            return false;
        }
        return !$this->docker($record['target'])->holdsImage($record['operator_image']);
    }

    /**
     * The containers of a boot whose operator image the daemon no longer holds. Only that image
     * stops them and retires their registration, so the boot cannot be retired while any exists.
     *
     * @param array<string,mixed>|null $record
     * @return list<string>
     */
    public function orphanedContainers(?array $record): array
    {
        return $this->operatorLost($record) ? $this->remainingContainers($record) : [];
    }

    /**
     * @param array<string,mixed> $record
     * @return list<string>
     */
    private function remainingContainers(array $record): array
    {
        $manifest = AtomicFile::readJson($record['directory'] . '/manifest.json');
        if (($manifest['namespace'] ?? null) !== $record['namespace'] || ($manifest['bootId'] ?? null) !== $record['boot_id']) {
            throw new \RuntimeException('Worker cleanup identity differs from the saved manifest.');
        }
        return preg_split('/\s+/', $this->bootContainers($this->docker($record['target']), $manifest), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Fails before anything is changed when the boot's operator image left the daemon while
     * containers of the boot still exist.
     *
     * @param array<string,mixed>|null $record
     */
    public function assertRetirable(?array $record): void
    {
        $containers = $this->orphanedContainers($record);
        if ($containers !== []) {
            throw new \RuntimeException(
                'The worker operator image ' . $record['operator_image'] . ' is no longer in the Docker daemon, and only it can retire worker boot '
                . $record['boot_id'] . ', whose containers still exist: ' . implode(', ', $containers) . '. Nothing was changed.',
            );
        }
    }

    /**
     * Retires a boot whose operator image left the daemon, once no container of the boot exists.
     * The boot's registration in the database is not touched; the caller answers for it.
     *
     * @param array<string,mixed> $record
     */
    public function retireWithoutOperator(array &$record): void
    {
        if (!$this->operatorLost($record)) {
            throw new \LogicException('The worker boot still has its operator image; retire it through the operator.');
        }
        $this->assertRetirable($record);
        $this->cleanupIpc($record);
        $record['operator_lost'] = true;
        $this->phase($record, 'retired');
        $this->cleanupControllerTag($record);
    }

    /**
     * Retires a boot whose registration is about to be deleted with its database. Without
     * containers it has nothing left to stop, so the operator is not asked. An operator that a
     * killed run left behind can still create one, so those end first.
     *
     * @param array<string,mixed> $record
     */
    public function discard(array &$record): void
    {
        if (self::settled($record)) {
            $this->retire($record);
            return;
        }
        $this->endInterruptedOperators($record);
        if ($this->remainingContainers($record) !== []) {
            $this->retire($record);
            return;
        }
        $this->cleanupIpc($record);
        $this->phase($record, 'retired');
        $this->cleanupControllerTag($record);
    }

    /**
     * Whether the boot retires without its operator: it is retired, or it never reached admission.
     *
     * @param array<string,mixed> $record
     */
    private static function settled(array $record): bool
    {
        return empty($record) || ($record['phase'] ?? null) === 'retired'
            || (in_array($record['phase'] ?? null, ['preparing', 'prepared'], true) && isset($record['preparation']));
    }

    /**
     * Retires a boot whose containers left the daemon before their removal was recorded, as
     * after `docker system prune`. The caller answers for the containers having been removed;
     * the operator checks that against the daemon and the database. Any release's operator image
     * serves, so a boot whose own image is gone retires in the database as well.
     *
     * @param array<string,mixed> $record
     */
    public function retireRemoved(array &$record, string $operatorImage): void
    {
        if (self::settled($record) && empty($record['operator_lost'])) {
            $this->retire($record);
            return;
        }
        $this->assertRemoved($record);
        $this->retireThrough($record, [...$record, 'operator_image' => $operatorImage], 'recover-removed');
    }

    /**
     * Fails before anything is changed when the caller states that the containers of a boot were
     * removed and the daemon still has one.
     *
     * @param array<string,mixed>|null $record
     */
    public function assertRemoved(?array $record): void
    {
        if ($record === null || (self::settled($record) && empty($record['operator_lost']))) {
            return;
        }
        $containers = $this->remainingContainers($record);
        if ($containers !== []) {
            throw new \RuntimeException('Containers of worker boot ' . $record['boot_id'] . ' still exist: ' . implode(', ', $containers) . '. They retire without --workers-removed. Nothing was changed.');
        }
    }

    /** @param array<string,mixed> $record */
    public function retire(array &$record): void
    {
        if (empty($record)) {
            return;
        }
        if (($record['phase'] ?? null) === 'retired') {
            $this->cleanupControllerTag($record);
            return;
        }
        if (in_array($record['phase'] ?? null, ['preparing', 'prepared'], true) && isset($record['preparation'])) {
            $this->retireUnadmitted($record);
            return;
        }
        try {
            $this->retireThrough($record, $record, 'recover');
        } catch (\RuntimeException $error) {
            if (self::interrupted($error)) {
                throw $error;
            }
            try {
                $containers = $this->remainingContainers($record);
            } catch (\RuntimeException) {
                throw $error;
            }
            if ($containers !== []) {
                throw $error;
            }
            throw new OperatorOutcomeUnconfirmed(
                'Worker boot ' . $record['boot_id'] . ' could not be retired, and no container of it exists in the Docker daemon.'
                . ' If they were removed outside Baander, as docker system prune does, retire the boot with --workers-removed. ' . $error->getMessage(),
                previous: $error,
            );
        }
    }

    /**
     * @param array<string,mixed> $record
     * @param array<string,mixed> $operator the record the operator runs from, which can name another operator image
     */
    private function retireThrough(array &$record, array $operator, string $action): void
    {
        $this->phase($record, 'retirement_unconfirmed');
        $this->endInterruptedOperators($record);
        $status = $this->reconcile($operator, 'status');
        if (
            ($status['namespace'] ?? null) === ($record['namespace'] ?? null)
            && ($status['bootId'] ?? null) === ($record['boot_id'] ?? null)
            && ($status['retirement'] ?? null) === 'unregistered'
            && ($status['reservation'] ?? null) === 'none'
            && ($status['units'] ?? null) === []
        ) {
            $manifest = AtomicFile::readJson($record['directory'] . '/manifest.json');
            if (
                ($manifest['namespace'] ?? null) !== $record['namespace']
                || ($manifest['bootId'] ?? null) !== $record['boot_id']
            ) {
                throw new \RuntimeException('Worker cleanup identity differs from the saved manifest.');
            }
            $docker = $this->docker($record['target']);
            if ($this->bootContainers($docker, $manifest) !== '') {
                throw new \RuntimeException('Unregistered worker containers require explicit investigation before cleanup.');
            }
            $this->cleanupIpc($record);
            unset($record['operator_lost']);
            $this->phase($record, 'retired');
            $this->cleanupControllerTag($record);
            return;
        }
        $result = $this->reconcile($operator, $action);
        if (($result['state'] ?? null) !== 'retired') {
            throw new \RuntimeException('Worker retirement was not confirmed; the instance remains blocked.');
        }
        $this->cleanupIpc($record);
        unset($record['operator_lost']);
        $this->phase($record, 'retired');
        $this->cleanupControllerTag($record);
    }

    /**
     * Runs a read-only or resumable operator action again when the operator ran but did not
     * confirm its outcome. Recovery commits each unit's proof separately and resumes after the
     * last committed one, and only the proofs of both units release the namespace, so a repeat
     * cannot skip containment. A timed-out, cancelled or signalled run throws a command failure
     * instead and is not repeated: its Docker work can still be running.
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private function reconcile(array $record, string $action): array
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $this->invoke($record, $action);
            } catch (OperatorOutcomeUnconfirmed $error) {
                if ($attempt >= self::RECONCILE_ATTEMPTS) {
                    throw $error;
                }
                $this->retryDelay();
            }
        }
    }

    /** Gives a loaded Docker daemon time before the next reconciliation attempt. */
    protected function retryDelay(): void
    {
        usleep(10_000_000);
    }
}
