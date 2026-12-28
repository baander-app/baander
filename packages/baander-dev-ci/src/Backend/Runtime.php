<?php

declare(strict_types=1);

namespace Baander\DevCi\Backend;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Containers\Docker\TargetResolver;
use Baander\Containers\Resources\ComposeProject;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

class Runtime
{
    public const string RUN_DIRECTORY = '/tmp/baander-run';
    public const string SWOOLE_LOADER = '/usr/local/etc/php/conf.d/docker-php-ext-swoole.ini';
    /** The reports scripts/backend-test-runner.php writes for a lane, named after the lane. */
    private const array LANE_REPORTS = ['.junit.xml', '.cov', '.locks.json', '.result.json'];
    /**
     * Prepares the application of a database lane, then becomes the command in its arguments.
     *
     * The test environment's default HMAC mode reads the committed test secret; a run with
     * OAUTH_ACCESS_TOKEN_SIGNING=rsa signs with a key pair the application creates. The setup
     * collects no coverage, so it runs without the lane's Xdebug mode.
     */
    private const string SERVICE_SETUP = <<<'SH'
        (
            export XDEBUG_MODE=off
            php -d memory_limit=512M bin/console cache:clear --env=test --no-debug
            if [ "${OAUTH_ACCESS_TOKEN_SIGNING:-hmac}" = rsa ]; then
                php -d memory_limit=512M bin/console app:oauth:generate-keys --no-interaction --env=test
            fi
            php -d memory_limit=512M bin/console doctrine:migrations:migrate --no-interaction --env=test
            php -d memory_limit=512M bin/console doctrine:migrations:migrate --no-interaction --env=test
        )
        exec "$@"
        SH;
    /** Each live process of a container: PID, state, the kernel function it waits in, and its command line. */
    private const string PROCESS_LISTING = <<<'SH'
        for process in /proc/[0-9]*; do
            command=$(cat "$process/cmdline" 2>/dev/null | tr '\0' ' ')
            [ -z "$command" ] || printf '%s\t%s\t%s\t%s\n' "${process#/proc/}" \
                "$(sed -n 's/^State:[[:space:]]*//p' "$process/status" 2>/dev/null)" "$(cat "$process/wchan" 2>/dev/null)" "$command"
        done
        SH;
    public float $deadline;
    public bool $stopped = false;
    /** @var list<string> */
    public array $containers = [];
    /** @var list<string> */
    public array $networks = [];
    /** @var list<string> */
    public array $projects = [];
    /** @var array<string,array<string,string>> */
    public array $projectEnvironments = [];
    /** @var list<string> */
    public array $projectContainers = [];
    /** @var list<string> */
    public array $projectNetworks = [];
    /** @var array<string,string> */
    public readonly array $environment;
    public readonly bool $disableSwoole;
    public string $prefix;
    public string $image;
    public ?string $archive = null;
    private EngineExecutor $executor;
    private ?Client $dockerAdapter = null;
    private ?ResourceLedger $ledger = null;
    /** @var array<string,string> */
    private array $serviceImages = [];
    /** @var array<string,ComposeProject> */
    private array $ownedProjects = [];
    public readonly ToolingConfiguration $configuration;
    public readonly ApplicationLayout $layout;
    private bool $independent = false;
    /** @var array{containers:list<string>,networks:list<string>,volumes:list<string>} */
    public array $resources = ['containers' => [], 'networks' => [], 'volumes' => []];
    /** @var list<string> */
    public array $cleanupErrors = [];

    /** @param array<string,string>|null $environment */
    public function __construct(
        public readonly string $artifacts,
        float $timeout,
        public readonly string $root,
        ?array $environment = null,
        ?ToolingConfiguration $configuration = null,
    ) {
        $this->environment = $environment ?? getenv();
        $disable = $this->environment['BAANDER_TEST_DISABLE_SWOOLE'] ?? '0';
        if (!in_array($disable, ['0', '1'], true)) {
            throw new \InvalidArgumentException('BAANDER_TEST_DISABLE_SWOOLE must be 0 or 1');
        }
        $this->disableSwoole = $disable === '1';
        $this->configuration = $configuration ?? ToolingConfiguration::forRepository($root, $this->environment);
        $this->layout = ApplicationLayout::load($root . '/packages/baander-configuration/resources/application-layout.json');
        $this->deadline = self::now() + $timeout;
        $this->prefix = 'baander-tests-' . bin2hex(random_bytes(6));
        $this->image = $this->configuration->images->role('application')->reference;
        $this->executor = new EngineExecutor(ExecutionContext::bounded($timeout, $this->environment, $root));
    }

    public static function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    public function close(): void
    {
        $this->executor->close();
    }

    public function connect(?Target $target = null): void
    {
        if ($this->dockerAdapter !== null) {
            throw new RuntimeException('Docker target is already connected');
        }
        $target ??= new TargetResolver($this->executor, $this->environment)->resolve($this->configuration->docker, $this->artifacts . '/transport');
        $this->dockerAdapter = new Client($this->executor, $target, $this->environment);
        $this->ledger = new ResourceLedger($this->artifacts . '/ownership.json', $this->dockerAdapter, $this->environment);
        $this->image = $this->dockerAdapter->resolveImage($this->configuration->images->role('application'), false)->id;
        $inspection = json_decode($this->docker(['image', 'inspect', '--', $this->image])->stdout, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($inspection) || count($inspection) !== 1 || !is_array($inspection[0])
            || ApplicationLayout::fromImage($inspection[0])->toArray() !== $this->layout->toArray()) {
            throw new RuntimeException('Backend image layout differs from the selected source layout');
        }
    }

    /** @return array{int, int} the processors and the bytes of memory of the machine the containers run on */
    public function hostSize(): array
    {
        $size = explode(' ', trim($this->docker(['info', '--format', '{{.NCPU}} {{.MemTotal}}'])->stdout));
        if (count($size) !== 2 || !ctype_digit($size[0]) || !ctype_digit($size[1])) {
            throw new RuntimeException('The Docker daemon does not say how large its machine is');
        }
        return [(int) $size[0], (int) $size[1]];
    }

    /** @param non-empty-list<string> $arguments
     * @param array<string,string>|null $env
     */
    public function run(
        array $arguments,
        ?string $cwd = null,
        ?array $env = null,
        ?string $input = null,
        ?float $timeout = 120,
        bool $check = true,
        ?string $logPath = null,
        bool $interactive = false,
    ): ProcessResult {
        $process = $this->startCommand($arguments, $cwd, $env, $input, $timeout, $logPath, $interactive);
        return $this->waitCommand($process, $check);
    }

    /** @param non-empty-list<string> $arguments
     * @param array<string,string>|null $env
     */
    public function startCommand(
        array $arguments,
        ?string $cwd = null,
        ?array $env = null,
        ?string $input = null,
        ?float $timeout = null,
        ?string $logPath = null,
        bool $interactive = false,
    ): RunningProcess {
        if (!$this->independent) {
            if ($this->stopped) {
                throw new CommandFailure('Backend run interrupted', 143);
            }
            $remaining = $this->deadline - self::now();
            if ($remaining <= 0) {
                throw new CommandFailure('Backend overall timeout expired', 124);
            }
            $timeout = $timeout === null ? $remaining : min($timeout, $remaining);
        }
        return $this->executor->start(new ProcessSpec(
            argv: $arguments,
            cwd: $cwd ?? $this->root,
            environment: $env ?? $this->environment,
            timeout: $timeout,
            stdin: $input,
            logPath: $logPath,
            passthrough: $interactive,
            processGroup: !$interactive,
            ignoreCancellation: $this->independent,
            appendLog: true,
        ));
    }

    public function waitCommand(RunningProcess $process, bool $check = true): ProcessResult
    {
        try {
            return $this->executor->wait($process, new CompletionPolicy($check ? [0] : null));
        } catch (CommandFailure $error) {
            if (!$this->independent && ($error->result?->timedOut || $error->result?->cancelled || $error->result?->signal !== null)) {
                $this->stopped = true;
            }
            throw $error;
        }
    }

    private function checkpoint(): void
    {
        if (!$this->independent) {
            if ($this->stopped) {
                throw new CommandFailure('Backend run interrupted', 143);
            }
            if ($this->deadline <= self::now()) {
                throw new CommandFailure('Backend overall timeout expired', 124);
            }
        }
        $this->executor->checkpoint();
    }

    /** @param list<string> $arguments
     * @param array<string,string>|null $env
     */
    public function docker(array $arguments, ?string $log = null, bool $check = true, ?array $env = null, ?float $timeout = null): ProcessResult
    {
        $this->checkpoint();
        try {
            return ($this->dockerAdapter ?? throw new RuntimeException('Docker target is not connected'))->run(
                $arguments,
                env: $env,
                timeout: $timeout,
                check: $check,
                logPath: $log,
                appendLog: true,
            );
        } catch (CommandFailure $error) {
            if (!$this->independent && ($error->result?->timedOut || $error->result?->cancelled || $error->result?->signal !== null)) {
                $this->stopped = true;
            }
            throw $error;
        }
    }

    /** @param list<string> $arguments */
    public function compose(string $project, array $arguments, ?string $log = null, bool $check = true): ProcessResult
    {
        $this->checkpoint();
        if (!in_array($project, $this->projects, true)) {
            throw new RuntimeException('Unregistered Compose test project: ' . $project);
        }
        return $this->ownedProjects[$project]->run($arguments, $log, $check);
    }

    public function serviceContainer(string $project, string $service): string
    {
        $identifiers = preg_split('/\s+/', trim($this->compose($project, ['ps', '--quiet', $service])->stdout));
        if (count($identifiers) !== 1 || preg_match('/^[a-f0-9]{12,64}$/D', $identifiers[0]) !== 1) {
            throw new RuntimeException('Expected one running ' . $service . ' container for Compose project ' . $project);
        }
        $identifier = $identifiers[0];
        if (!in_array($identifier, $this->projectContainers, true)) {
            $this->containers[] = $identifier;
            $this->projectContainers[] = $identifier;
        }
        return $identifier;
    }

    public function prepareArchive(): void
    {
        if (($this->environment['BAANDER_TEST_CHECKOUT_IN_IMAGE'] ?? '') === '1') {
            return;
        }
        [, , $this->archive] = StaticCheck::prepareCheckout($this->executor, $this->root, $this->artifacts);
    }

    public function createApp(
        string $lane,
        string $network = 'none',
        bool $privileged = false,
        bool $services = false,
        bool $coverage = false,
    ): string {
        $this->checkpoint();
        if ($services) {
            if (!in_array($network, $this->projects, true)) {
                throw new RuntimeException('Service app requires a registered Compose project');
            }
            $this->compose($network, ['up', '--detach', '--wait', '--wait-timeout', '60', 'app']);
            $name = $this->serviceContainer($network, 'app');
        } else {
            $name = $this->prefix . '-' . $lane;
            $this->containers[] = $name;
            $arguments = [
                '--user', '0:0',
                '--network', $network,
                '--label', 'com.baander.backend.run=' . $this->prefix,
                '--workdir', $this->layout->root,
                '--entrypoint', 'sh',
                '-e', 'APP_ENV=test',
                '-e', 'APP_DEBUG=0',
                '-e', 'XDEBUG_MODE=' . ($coverage ? 'coverage' : 'off'),
            ];
            if ($privileged) {
                $arguments[] = '--privileged';
            }
            ($this->ledger ?? throw new RuntimeException('Docker target is not connected'))->create(ResourceKind::Container, $name, [...$arguments, $this->image, '-c', 'exec sleep infinity']);
            $this->docker(['start', $name]);
        }
        if ($this->archive !== null) {
            $this->docker(['cp', $this->archive, $name . ':/tmp/checkout.tar']);
            $this->docker(['exec', $name, 'sh', '-ec', str_replace('APPLICATION_ROOT', escapeshellarg($this->layout->root), <<<'SH'
                rm -rf APPLICATION_ROOT
                mkdir -p APPLICATION_ROOT
                tar -xf /tmp/checkout.tar -C APPLICATION_ROOT
                rm /tmp/checkout.tar
                cp APPLICATION_ROOT/.env.example APPLICATION_ROOT/.env
                chown -R www-data:www-data APPLICATION_ROOT
                SH)]);
        }
        $this->docker(['exec', $name, 'sh', '-ec', 'mkdir -p ' . self::RUN_DIRECTORY . '; chown www-data:www-data ' . self::RUN_DIRECTORY]);
        if ($this->disableSwoole) {
            $this->qualifyWithoutSwoole($name, $lane);
        }
        return $name;
    }

    public function startServices(string $lane, bool $coverage = false, bool $privileged = true): string
    {
        $this->checkpoint();
        $this->serviceImages['postgres'] ??= $this->databaseImage();
        $this->serviceImages['fixtureRedis'] ??= ($this->dockerAdapter ?? throw new RuntimeException('Docker target is not connected'))->resolveImage($this->configuration->images->role('fixtureRedis'), false)->id;
        $project = $this->prefix . '-' . $lane;
        if (in_array($project, $this->projects, true)) {
            throw new RuntimeException('Compose test project already registered: ' . $project);
        }
        $this->projects[] = $project;
        $this->projectEnvironments[$project] = array_replace($this->environment, [
            'BAANDER_TEST_IMAGE' => $this->image,
            'BAANDER_APP_HOME' => $this->layout->root,
            'BAANDER_TEST_POSTGRES_IMAGE' => $this->serviceImages['postgres'],
            'BAANDER_TEST_REDIS_IMAGE' => $this->serviceImages['fixtureRedis'],
            'BAANDER_TEST_XDEBUG_MODE' => $coverage ? 'coverage' : 'off', 'BAANDER_TEST_APP_PRIVILEGED' => $privileged ? 'true' : 'false']);
        $owner = new ComposeProject($this->artifacts . '/' . $project . '.ownership.json', $this->dockerAdapter ?? throw new RuntimeException('Docker target is not connected'), $this->environment);
        $owner->prepare($project, $this->root . '/compose.test.yaml', $this->root, $this->projectEnvironments[$project], $this->layout->root);
        $this->ownedProjects[$project] = $owner;
        $this->networks[] = $project . '_private';
        $this->projectNetworks[] = $project . '_private';
        $this->compose($project, ['up', '--detach', '--wait', '--wait-timeout', '60', 'postgres', 'redis']);
        $this->serviceContainer($project, 'postgres');
        $this->serviceContainer($project, 'redis');
        return $project;
    }

    /**
     * Without an explicit selection the database image is built from this checkout's
     * Dockerfile, so service stacks never start from an absent or stale local tag. The build
     * runs from Docker's cache unless its sources changed, and the stacks use its image ID.
     */
    private function databaseImage(): string
    {
        $selection = $this->configuration->images->role('postgres');
        if ($this->configuration->provenance['images.postgres.reference'] !== 'defaults') {
            return ($this->dockerAdapter ?? throw new RuntimeException('Docker target is not connected'))->resolveImage($selection, false)->id;
        }
        $sources = $this->root . '/docker/postgres';
        // Compose resolves only tagged images. A tag named after the sources' digest leaves the
        // default tag alone and keeps concurrent runs of different checkouts from retagging
        // each other's build.
        $tag = preg_replace('~:[^:/]+$~', '', $selection->reference) . ':build-' . substr(self::sourceDigest($sources), 0, 12);
        // Provenance attestations would give every cached rebuild a new image ID.
        $this->docker(['build', '--provenance=false', '--tag', $tag, '--file', $sources . '/Dockerfile', dirname($sources)], $this->artifacts . '/postgres-image.log');
        return trim($this->docker(['image', 'inspect', '--format', '{{.Id}}', $tag])->stdout);
    }

    /** xxh128 over every file's relative path and content digest, in path order. */
    private static function sourceDigest(string $directory): string
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[substr($file->getPathname(), strlen($directory) + 1)] = $file->getPathname();
        }
        ksort($files, SORT_STRING);
        $digest = hash_init('xxh128');
        foreach ($files as $relative => $path) {
            hash_update($digest, $relative . "\0" . hash_file('xxh128', $path) . "\n");
        }
        return hash_final($digest);
    }

    /** @param list<string> $arguments */
    public function helper(string $app, array $arguments, ?string $log = null, bool $check = true): ProcessResult
    {
        $this->docker(['exec', $app, 'chown', '-R', 'www-data:www-data', self::RUN_DIRECTORY]);
        return $this->docker(['exec', '--user', 'www-data', $app, ...StaticCheck::UMASK, 'php', '-d', 'memory_limit=2G',
            'scripts/backend-test-runner.php', ...$arguments], $log, $check);
    }

    /** @param array{files:list<string>,processes:int,batch:int,services:bool,privileged:bool} $spec
     * @return array{app:string,lane:string,run:string,preparation:float,process:RunningProcess}
     */
    public function startLane(string $lane, array $spec, string $run, bool $coverage): array
    {
        $this->checkpoint();
        $started = self::now();
        $network = $spec['services'] ? $this->startServices($lane, $coverage, $spec['privileged']) : 'none';
        $app = $this->createApp($lane, $network, $spec['privileged'], $spec['services'], $coverage);
        $log = $this->artifacts . '/' . $lane . '.log';
        try {
            $this->docker(['cp', $run . '/.', $app . ':' . self::RUN_DIRECTORY]);
            $this->docker(['exec', $app, 'chown', '-R', 'www-data:www-data', self::RUN_DIRECTORY]);
            // The setup belongs to the lane's own process, so the database lanes set up side by side.
            $setup = $spec['services'] ? ['sh', '-ec', self::SERVICE_SETUP, 'sh'] : [];
            $process = ($this->dockerAdapter ?? throw new RuntimeException('Docker target is not connected'))->start(
                ['exec', '--user', 'www-data', $app, ...StaticCheck::UMASK, ...$setup, 'php', '-d', 'memory_limit=2G', 'scripts/backend-test-runner.php', 'run', self::RUN_DIRECTORY, $lane],
                logPath: $log,
                appendLog: true,
            );
            $preparation = self::now() - $started;
            return compact('app', 'lane', 'run', 'preparation', 'process');
        } catch (Throwable $error) {
            $this->collectLane($app, $lane, $run);
            throw $error;
        }
    }

    /** @param array{app:string,lane:string,run:string,preparation:float,process:RunningProcess} $lane */
    public function finishLane(array $lane): int
    {
        try {
            $result = $this->waitCommand($lane['process'], false);
            printf(
                "%s: exit %d, %.1fs; %s/%s.log\n",
                $lane['lane'],
                $result->exitCode,
                $lane['preparation'] + $result->duration,
                $this->artifacts,
                $lane['lane'],
            );
            return $result->exitCode;
        } finally {
            $this->collectLane($lane['app'], $lane['lane'], $lane['run']);
        }
    }

    public function collectLane(string $app, string $lane, string $run): void
    {
        $destination = $this->artifacts . '/' . $lane;
        if (!is_dir($destination)) {
            mkdir($destination, 0700, true);
        }
        try {
            // The run directory also holds the static-analysis cache that discovery warmed, so only
            // the lane's own reports come back. A report the lane did not write is not copied.
            $this->independently(function () use ($app, $lane, $destination): void {
                foreach (self::LANE_REPORTS as $suffix) {
                    $this->docker(['cp', $app . ':' . self::RUN_DIRECTORY . '/' . $lane . $suffix, $destination . '/' . $lane . $suffix], check: false, timeout: 30);
                }
                if (!is_file($destination . '/' . $lane . '.result.json')) {
                    // The lane crashed or ran out of time: keep which test each process was in.
                    $this->docker(['exec', $app, 'sh', '-c', self::PROCESS_LISTING], $destination . '/processes.log', check: false, timeout: 30);
                    $this->docker(['cp', $app . ':' . self::RUN_DIRECTORY . '/' . $lane . '.started', $destination . '/started'], check: false, timeout: 30);
                }
            });
            foreach (glob($destination . '/' . $lane . '.*') ?: [] as $path) {
                if (is_file($path) && !copy($path, $run . '/' . basename($path))) {
                    throw new RuntimeException('Cannot retain lane report: ' . $path);
                }
            }
        } catch (Throwable $error) {
            fwrite(STDERR, 'Artifact collection failed for ' . $lane . ': ' . $error->getMessage() . "\n");
        }
    }

    /** @template T
     * @param callable():T $operation
     * @return T
     */
    private function independently(callable $operation): mixed
    {
        if ($this->independent) {
            return $operation();
        }
        $previous = $this->executor;
        $docker = $this->dockerAdapter;
        $this->executor = new EngineExecutor(ExecutionContext::bounded($this->configuration->budgets->seconds('cleanup'), $this->environment, $this->root, true));
        $this->dockerAdapter = $docker === null ? null : new Client($this->executor, $docker->target, $this->environment);
        $this->independent = true;
        try {
            return $operation();
        } finally {
            $this->executor->close();
            $this->executor = $previous;
            $this->dockerAdapter = $docker;
            $this->independent = false;
        }
    }

    /** @return array{containers:list<string>,networks:list<string>,volumes:list<string>} */
    public function inventory(string $phase): array
    {
        return $this->independently(function () use ($phase): array {
            $resources = ['containers' => [], 'networks' => [], 'volumes' => []];
            $standalone = $this->inventoryCommand(
                ['ps', '-a', '-q', '--filter', 'label=com.baander.backend.run=' . $this->prefix],
                $this->artifacts . '/' . $phase . '-standalone-containers.log',
            );
            $resources['containers'] = trim($standalone->stdout) === '' ? [] : preg_split('/\s+/', trim($standalone->stdout));
            foreach ($this->projects as $project) {
                $listings = [
                    'containers' => ['ps', '-a', '-q'],
                    'networks' => ['network', 'ls', '-q'],
                    'volumes' => ['volume', 'ls', '-q'],
                ];
                foreach ($listings as $kind => $listing) {
                    $arguments = [...$listing, '--filter', 'label=com.docker.compose.project=' . $project];
                    $log = $this->artifacts . '/' . $phase . '-' . $project . '-' . $kind . '.log';
                    $result = $this->inventoryCommand($arguments, $log);
                    array_push($resources[$kind], ...array_filter(preg_split('/\s+/', trim($result->stdout)) ?: []));
                }
            }
            if ($resources['containers'] !== []) {
                $result = $this->inventoryCommand(
                    ['inspect', ...array_unique($resources['containers'])],
                    $this->artifacts . '/' . $phase . '-container-inspect.log',
                );
                foreach (json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR) as $container) {
                    foreach ($container['Mounts'] as $mount) {
                        if ($mount['Type'] === 'volume') {
                            $resources['volumes'][] = $mount['Name'];
                        }
                    }
                }
            }
            foreach ($resources as &$values) {
                $values = $values |> array_unique(...) |> array_values(...);
                sort($values, SORT_STRING);
            }
            return $resources;
        });
    }

    public function cleanup(): bool
    {
        return $this->independently(function (): bool {
            try {
                $this->resources = $this->inventory('before-cleanup');
                file_put_contents(
                    $this->artifacts . '/resources.json',
                    json_encode(
                        ['projects' => $this->projects, ...$this->resources],
                        JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
                    ) . "\n",
                );
            } catch (Throwable $error) {
                $this->cleanupErrors[] = $error->getMessage();
            }
            foreach (array_reverse($this->projects) as $project) {
                if (!isset($this->ownedProjects[$project])) {
                    continue;
                }
                try {
                    $report = $this->ownedProjects[$project]->cleanup($this->remainingCleanupBudget(), $this->artifacts . '/' . $project . '.compose.log');
                    if (!$report->successful()) {
                        $this->cleanupErrors[] = $report->message();
                    }
                } catch (Throwable $error) {
                    $this->cleanupErrors[] = $project . ': ' . $error->getMessage();
                }
            }
            foreach (array_reverse($this->containers) as $name) {
                if (in_array($name, $this->projectContainers, true)) {
                    continue;
                }
                $this->cleanupCommand(['logs', $name], 10, $this->artifacts . '/' . $name . '.container.log', removal: false);
            }
            try {
                $report = $this->ledger?->cleanup($this->remainingCleanupBudget());
                if ($report !== null && !$report->successful()) {
                    $this->cleanupErrors[] = $report->message();
                }
            } catch (Throwable $error) {
                $this->cleanupErrors[] = $error->getMessage();
            }
            foreach (array_reverse($this->networks) as $name) {
                if (!in_array($name, $this->projectNetworks, true)) {
                    $this->cleanupCommand(['network', 'rm', $name], 20);
                }
            }
            try {
                $remaining = $this->inventory('after-cleanup');
                foreach ($remaining as $kind => $values) {
                    if ($values !== []) {
                        $this->cleanupErrors[] = 'Compose ' . $kind . ' remain after cleanup: ' . implode(', ', $values);
                    }
                }
            } catch (Throwable $error) {
                $this->cleanupErrors[] = $error->getMessage();
            }
            try {
                $all = $this->inventoryCommand(['volume', 'ls', '-q'], $this->artifacts . '/after-cleanup-all-volumes.log');
                $surviving = array_intersect(preg_split('/\s+/', trim($all->stdout)) ?: [], $this->resources['volumes']);
                if ($surviving !== []) {
                    $this->cleanupErrors[] = 'Recorded volumes remain after cleanup: ' . implode(', ', $surviving);
                }
            } catch (Throwable $error) {
                $this->cleanupErrors[] = $error->getMessage();
            }
            if ($this->archive !== null && is_file($this->archive)) {
                unlink($this->archive);
            }
            if (is_dir($this->artifacts . '/source')) {
                try {
                    $this->run(['rm', '-rf', '--', $this->artifacts . '/source'], timeout: 120, check: false);
                } catch (Throwable $error) {
                    $this->cleanupErrors[] = 'Cannot remove prepared checkout ' . $this->artifacts . '/source: ' . $error->getMessage();
                }
            }
            foreach ($this->cleanupErrors as $error) {
                fwrite(STDERR, 'Cleanup failed: ' . $error . "\n");
            }
            return $this->cleanupErrors === [];
        });
    }

    private function remainingCleanupBudget(): float
    {
        return $this->executor->context->remaining()
            ?? throw new \LogicException('Backend cleanup requires a bounded execution context.');
    }

    /** @param list<string> $arguments
     * @param array<string,string>|null $env
     */
    private function cleanupCommand(array $arguments, float $timeout, ?string $log = null, ?array $env = null, bool $removal = true): void
    {
        try {
            $this->docker($arguments, $log, true, $env, $timeout);
        } catch (Throwable $error) {
            if ($removal) {
                $this->cleanupErrors[] = $error->getMessage();
            } else {
                fwrite(STDERR, 'Log collection failed: ' . $error->getMessage() . "\n");
            }
        }
    }

    /** @param list<string> $arguments */
    private function inventoryCommand(array $arguments, string $log): ProcessResult
    {
        try {
            $result = $this->docker($arguments, check: false, timeout: 15);
            file_put_contents($log, json_encode($arguments, JSON_THROW_ON_ERROR) . "\n" . $result->stdout . $result->stderr);
        } catch (Throwable $error) {
            file_put_contents($log, json_encode($arguments, JSON_THROW_ON_ERROR) . "\n" . $error->getMessage() . "\n");
            throw $error;
        }
        if ($result->exitCode !== 0 || $result->timedOut || $result->cancelled) {
            throw new RuntimeException('Could not inventory Docker resources; see ' . $log);
        }
        return $result;
    }

    /** @param array<string,mixed> $before
     * @param array<string,mixed>|null $after
     */
    public static function validateSwooleRuntime(array $before, ?array $after = null): void
    {
        if (($before['sapi'] ?? null) !== 'cli' || ($before['php_ini'] ?? null) !== '/usr/local/etc/php/php.ini'
            || !isset($before['configuration'][$before['php_ini']], $before['configuration'][self::SWOOLE_LOADER])
            || ($before['loader_symlink'] ?? true) || !in_array('swoole', $before['extensions'] ?? [], true)) {
            throw new RuntimeException('Unexpected PHP runtime or missing dedicated Swoole loader');
        }
        $directives = explode("\n", $before['loader'] ?? '')
            |> (static fn(array $lines): array => array_map(trim(...), $lines))
            |> (static fn(array $lines): array => array_filter($lines, static fn(string $line): bool => $line !== '' && !str_starts_with($line, ';')))
            |> array_values(...);
        if (count($directives) !== 1 || preg_match('/^extension\s*=\s*swoole(?:\.so)?$/D', $directives[0]) !== 1) {
            throw new RuntimeException('Unexpected dedicated Swoole loader contents');
        }
        if ($after === null) {
            return;
        }
        $configuration = $before['configuration'];
        unset($configuration[self::SWOOLE_LOADER]);
        $extensions = $before['extensions']
            |> (static fn(array $extensions): array => array_filter($extensions, static fn(string $name): bool => $name !== 'swoole'))
            |> array_values(...);
        sort($extensions, SORT_STRING);
        $actual = $after['configuration'] ?? [];
        ksort($configuration);
        ksort($actual);
        foreach (['php_version', 'binary', 'sapi', 'php_ini', 'xdebug_mode', 'xdebug_environment'] as $key) {
            if (($after[$key] ?? null) !== ($before[$key] ?? null)) {
                throw new RuntimeException('Swoole removal changed PHP runtime setting: ' . $key);
            }
        }
        if ($actual !== $configuration || ($after['extensions'] ?? []) !== $extensions
            || ($after['loader'] ?? null) !== null || ($after['loader_symlink'] ?? true)
            || ($after['native_symbols'] ?? ['missing']) !== [] || ($after['autoload'] ?? false) !== true) {
            throw new RuntimeException('Swoole removal changed an unexpected PHP runtime setting or autoload failed');
        }
    }

    public function qualifyWithoutSwoole(string $app, string $lane): void
    {
        $log = $this->artifacts . '/' . $lane . '.runtime.log';
        try {
            $before = $this->runtimeEvidence($app, $lane, 'before');
            self::validateSwooleRuntime($before);
            $this->docker(['exec', $app, 'rm', '--', self::SWOOLE_LOADER], $log);
            $after = $this->runtimeEvidence($app, $lane, 'after');
            self::validateSwooleRuntime($before, $after);
            file_put_contents($log, "Qualified PHP without Swoole; other extensions and configuration preserved.\n", FILE_APPEND);
        } catch (Throwable $error) {
            file_put_contents($log, $error->getMessage() . "\n", FILE_APPEND);
            throw $error;
        }
    }

    /** @return array<string,mixed> */
    private function runtimeEvidence(string $app, string $lane, string $phase): array
    {
        $path = $this->artifacts . '/' . $lane . '.runtime-' . $phase . '.json';
        $this->docker(['exec', '--user', 'www-data', $app, ...StaticCheck::UMASK, 'php', '-r', self::RUNTIME_PROBE, $phase, $this->layout->root], $path);
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    private const string RUNTIME_PROBE = <<<'PHP_PROBE'
$loader = '/usr/local/etc/php/conf.d/docker-php-ext-swoole.ini';
$scanned = array_values(array_filter(array_map('trim', explode(',', php_ini_scanned_files() ?: ''))));
$configuration = [];
foreach (array_merge([php_ini_loaded_file()], $scanned) as $file) {
    if ($file !== false) {
        $configuration[$file] = hash_file('xxh3', $file);
    }
}
$extensions = get_loaded_extensions();
sort($extensions);
$symbols = array_merge(
    get_declared_classes(),
    get_declared_interfaces(),
    get_declared_traits(),
    get_defined_functions()['internal'],
    array_keys(get_defined_constants()),
);
$symbols = array_values(array_filter(
    $symbols,
    static fn (string $name): bool => preg_match('/^(?:swoole(?:[\\\\_]|$)|co\\\\)/i', $name) === 1,
));
$evidence = [
    'php_version' => PHP_VERSION,
    'binary' => PHP_BINARY,
    'sapi' => PHP_SAPI,
    'php_ini' => php_ini_loaded_file(),
    'configuration' => $configuration,
    'xdebug_mode' => ini_get('xdebug.mode'),
    'xdebug_environment' => getenv('XDEBUG_MODE'),
    'extensions' => $extensions,
    'native_symbols' => $symbols,
    'loader' => is_file($loader) ? file_get_contents($loader) : null,
    'loader_symlink' => is_link($loader),
    'autoload' => false,
];
try {
    if ($argv[1] === 'after') {
        require $argv[2] . '/vendor/autoload.php';
        $evidence['autoload'] = true;
    }
} catch (Throwable $error) {
    $evidence['error'] = $error->getMessage();
}
echo json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
exit(isset($evidence['error']) ? 1 : 0);
PHP_PROBE;
}
