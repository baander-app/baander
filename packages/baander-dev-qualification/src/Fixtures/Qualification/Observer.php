<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Qualification;

use Baander\Configuration\ApplicationLayout;
use Baander\Containers\Docker\Client;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\Process\Execution\RunningProcess;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;

final class Observer
{
    public const float SAMPLE_INTERVAL_SECONDS = .5;
    /** Where the image overlay puts this package's qualification sources. */
    private const string SOURCES = 'packages/baander-dev-qualification/src/Fixtures/Qualification/';
    /** Writes the request document from stdin; the rename keeps the observer from reading a partial one. */
    private const string PUBLISH = 'cat > /state/next.json && mv -f /state/next.json /state/current.json';
    private const float ANSWER_SECONDS = 10;
    private ?RunningProcess $process = null;
    private ?string $id = null;
    private readonly ResourceLedger $ledger;
    /** @var array{roles:array<string,int>,phase:string}|null */
    private ?array $published = null;
    private int $streamed = 0;

    public function __construct(
        private readonly Client $docker,
        private readonly Runtime $runtime,
        private readonly string $directory,
        private readonly string $image,
        private readonly ApplicationLayout $layout,
        private readonly int $memoryMiB = 128,
    ) {
        PrivateDirectory::prepare($directory);
        if (preg_match('/^sha256:[a-f0-9]{64}$/D', $image) !== 1 || $memoryMiB < 64) {
            throw new \InvalidArgumentException('Observer requires an immutable image and at least 64 MiB.');
        }
        $this->ledger = new ResourceLedger($directory . '/observer-resources.json', $docker, $runtime->environment);
    }

    /** @return array<string,mixed> */
    public function start(float $deadlineSeconds): array
    {
        if ($this->process !== null || $deadlineSeconds <= 0 || !is_finite($deadlineSeconds)) {
            throw new \RuntimeException('Observer already started or deadline is invalid.');
        }
        $program = self::bootstrap($this->layout);
        $name = 'baander-qualification-observer-' . bin2hex(random_bytes(12));
        // Docker's default AppArmor profile admits ptrace reads only of peers under the same profile,
        // so it hides /proc/<pid>/exe of each runc init still carrying runc's label; unconfined, the
        // SYS_PTRACE capability alone governs those reads. The application image's HEALTHCHECK would
        // boot a console inside the observer every 30 s and charge its memory to the measured host.
        // The samples reach the harness through the attached stream alone, so the daemon keeps no log
        // of them on the measured host. PHP runs without ini files: no OPcache and no shared extensions.
        $this->id = $this->ledger->create(ResourceKind::Container, $name, [
            '--pid=host', '--cgroupns=host', '--network', 'none', '--read-only', '--user', '0:0',
            '--cap-drop', 'ALL', '--cap-add', 'SYS_PTRACE', '--security-opt', 'no-new-privileges', '--security-opt', 'label=disable',
            '--security-opt', 'apparmor=unconfined', '--no-healthcheck', '--log-driver', 'none', ...HostSampler::harnessLabel('observer'),
            '--mount', 'type=bind,src=/proc,dst=/host/proc,readonly',
            '--mount', 'type=bind,src=/sys/fs/cgroup,dst=/host/cgroup,readonly',
            '--tmpfs', '/state:rw,noexec,nosuid,nodev,size=8m,mode=0700',
            '--memory', $this->memoryMiB . 'm', '--memory-swap', $this->memoryMiB . 'm', '--pids-limit', '32',
            '--entrypoint', 'php', $this->image, '-n', '-d', 'display_errors=0', '-d', 'memory_limit=64M', '-r', $program, (string) $deadlineSeconds,
        ]);
        $this->process = $this->docker->start(
            ['start', '--attach', $this->id],
            timeout: $deadlineSeconds + 30,
            logPath: $this->directory . '/host-raw.jsonl',
            stderrLogPath: $this->directory . '/observer.stderr',
        );
        AtomicFile::writeJson($this->directory . '/observer.json', ['version' => 1, 'id' => $this->id, 'name' => $name,
            'image' => $this->image, 'memoryMiB' => $this->memoryMiB, 'proc' => '/proc', 'cgroup' => '/sys/fs/cgroup']);
        $this->runtime->await(fn(): bool => $this->isRunning(), 15, .1, 'Observer container did not start.');
        return $this->update([], 'startup');
    }

    /** Loads the sampler's two classes by path; the application's class map would cost the guest more than they do. */
    public static function bootstrap(ApplicationLayout $layout): string
    {
        $require = static fn(string $class): string => 'require ' . var_export($layout->path(self::SOURCES . $class . '.php'), true) . '; ';
        return $require('HostSampler') . $require('Observer')
            . '\\Baander\\DevQualification\\Fixtures\\Qualification\\Observer::serve((float)$argv[1]);';
    }

    /**
     * Hands the observer the roles to map and the phase to stamp, and returns the target host's clock as
     * the first sample taken after the call. A changed request is written with one shell, and its marker
     * is the first sample that carries it; an unchanged one starts no process in the guest.
     *
     * @param array<string,int> $roles
     * @return array{monotonic:float,epochSeconds:float}
     */
    public function update(array $roles, string $phase): array
    {
        if ($this->id === null || preg_match('/^[a-z][a-z0-9-]*$/D', $phase) !== 1) {
            throw new \RuntimeException('Observer is not started or phase is invalid.');
        }
        foreach ($roles as $role => $pid) {
            if (preg_match('/^[a-z][a-z0-9-]*$/D', $role) !== 1 || $pid < 1) {
                throw new \InvalidArgumentException('Observer roles require canonical names and positive host PIDs.');
            }
        }
        $document = ['roles' => $roles, 'phase' => $phase];
        if ($document === $this->published) {
            if (!$this->alive()) {
                throw new \RuntimeException('Observer exited before it returned a target-host clock marker.');
            }
            iterator_count($this->samples());
            return $this->clock(null);
        }
        $request = bin2hex(random_bytes(8));
        $this->docker->run(
            ['exec', '-i', $this->id, 'sh', '-c', self::PUBLISH],
            input: json_encode($document + ['request' => $request], JSON_THROW_ON_ERROR),
            timeout: 10,
        );
        $this->published = $document;
        return $this->clock($request);
    }

    private function isRunning(): bool
    {
        if ($this->id === null) {
            return false;
        }
        return trim($this->docker->run(['inspect', '--format', '{{.State.Running}}', $this->id], check: false)->stdout) === 'true';
    }

    public function alive(): bool
    {
        return $this->process !== null && $this->runtime->alive($this->process);
    }

    /** @return array<string,mixed> */
    public function stop(): array
    {
        $normal = false;
        if ($this->id !== null && $this->process !== null && $this->alive()) {
            $this->docker->run(['exec', $this->id, 'touch', '/state/stop'], timeout: 10);
            $result = $this->runtime->wait($this->process, false);
            $normal = $result->exitCode === 0 && !$result->timedOut && !$result->cancelled;
        }
        $cleanup = $this->ledger->cleanup($this->runtime->configuration->budgets->seconds('cleanup'));
        if (!$cleanup->successful()) {
            throw new \RuntimeException('Observer cleanup remains incomplete.');
        }
        return ['normalExit' => $normal, 'resourcesRemoved' => true];
    }

    /** @param list<array<string,mixed>> $containers
     * @return array<string,int>
     */
    public static function rolesFromInspection(array $containers, string $deploymentName, string $owner): array
    {
        $roles = [];
        foreach ($containers as $container) {
            $labels = $container['Config']['Labels'] ?? [];
            $service = $labels['com.docker.compose.service'] ?? null;
            $worker = $labels['app.baander.worker.role'] ?? null;
            if (($labels['org.baander.preset.owner'] ?? null) === $owner && in_array($service, ['web', 'postgres', 'redis', 'gateway'], true)) {
                $role = $service;
            } elseif (($labels['app.baander.worker.namespace'] ?? null) === $deploymentName && in_array($worker, ['control', 'execution'], true)) {
                $role = $worker;
            } else {
                continue;
            }
            if (($container['State']['Running'] ?? null) !== true || !is_int($container['State']['Pid'] ?? null) || $container['State']['Pid'] < 1) {
                continue;
            }
            if (isset($roles[$role])) {
                throw new \RuntimeException('More than one container claims observer role ' . $role . '.');
            }
            $roles[$role] = $container['State']['Pid'];
        }
        return $roles;
    }

    /** Entry point executed only inside the owned observer container. */
    public static function serve(float $deadlineSeconds): void
    {
        $sampler = new HostSampler('/host/proc', '/host/cgroup');
        $deadline = hrtime(true) / 1e9 + $deadlineSeconds;
        $document = ['roles' => [], 'phase' => 'startup', 'request' => null];
        $sequence = 0;
        $next = hrtime(true) / 1e9;
        while (($now = hrtime(true) / 1e9) <= $deadline && !is_file('/state/stop')) {
            if (is_file('/state/current.json')) {
                $requested = json_decode(file_get_contents('/state/current.json'), true, flags: JSON_THROW_ON_ERROR);
                if ($requested['phase'] !== $document['phase']) {
                    $sequence = 0;
                }
                $document = $requested;
            }
            $roles = [];
            foreach (['observer' => getmypid(), ...$document['roles']] as $role => $pid) {
                $cgroup = @file_get_contents('/host/proc/' . $pid . '/cgroup');
                if (is_string($cgroup) && preg_match('/^0::(.+)$/m', $cgroup, $match) === 1) {
                    $roles[$role] = ['pid' => $pid, 'cgroup' => $match[1]];
                }
            }
            $epochSeconds = microtime(true);
            $sample = $sampler->capture($now, $sequence++, $roles);
            $sample['epochSeconds'] = $epochSeconds;
            $sample['phase'] = $document['phase'];
            $sample['requestedRoles'] = array_keys($document['roles']);
            $sample['request'] = $document['request'];
            $line = json_encode($sample, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
            if (strlen($line) > HostSampler::MAX_LINE_BYTES) {
                throw new \RuntimeException('Sample exceeds bounded JSONL record size.');
            }
            echo $line;
            flush();
            // Reading smaps_rollup walks each process's page tables, so a capture's cost grows with the memory
            // mapped on the host. The pause is at least the capture's own duration, which holds the sampler
            // under half a CPU; a capture delayed past its slot resumes the cadence instead of catching up.
            $next = max($next + self::SAMPLE_INTERVAL_SECONDS, hrtime(true) / 1e9 + $sample['captureWindowSeconds']);
            usleep((int) max(0, ($next - hrtime(true) / 1e9) * 1_000_000));
        }
    }

    public static function extractPhase(string $raw, string $destination, string $phase): void
    {
        $input = fopen($raw, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Observer output is missing.');
        }
        $output = fopen($destination, 'xb');
        if ($output === false) {
            fclose($input);
            throw new \RuntimeException('Measurement output already exists or cannot be created.');
        }
        chmod($destination, 0600);
        try {
            while (($line = fgets($input, HostSampler::MAX_LINE_BYTES + 1)) !== false) {
                $sample = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($sample['phase'] ?? null) === $phase && fwrite($output, $line) !== strlen($line)) {
                    throw new \RuntimeException('Cannot write complete measurement sample.');
                }
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * The clock of the first streamed sample that carries the request, or with no request, of the first
     * sample streamed after the samples already read.
     *
     * @return array{monotonic:float,epochSeconds:float}
     */
    private function clock(?string $request): array
    {
        $until = Runtime::now() + self::ANSWER_SECONDS;
        do {
            foreach ($this->samples() as $line) {
                if ($request !== null && !str_contains($line, '"request":"' . $request . '"')) {
                    continue;
                }
                $sample = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (is_array($sample) && is_numeric($sample['monotonic'] ?? null) && is_numeric($sample['epochSeconds'] ?? null)
                    && ($request === null || ($sample['request'] ?? null) === $request)) {
                    return ['monotonic' => (float) $sample['monotonic'], 'epochSeconds' => (float) $sample['epochSeconds']];
                }
            }
            if (!$this->alive()) {
                throw new \RuntimeException('Observer exited before it returned a target-host clock marker.');
            }
            $this->runtime->pause(.05);
        } while (Runtime::now() < $until);
        throw new \RuntimeException('Observer did not return a target-host clock marker.');
    }

    /**
     * The complete sample lines streamed since the last one read, one at a time: a call after a long
     * deployment step reads many.
     *
     * @return \Generator<int,string>
     */
    private function samples(): \Generator
    {
        $stream = @fopen($this->directory . '/host-raw.jsonl', 'rb');
        if ($stream === false) {
            return;
        }
        try {
            fseek($stream, $this->streamed);
            while (($line = fgets($stream, HostSampler::MAX_LINE_BYTES + 1)) !== false && str_ends_with($line, "\n")) {
                $this->streamed += strlen($line);
                yield $line;
            }
        } finally {
            fclose($stream);
        }
    }
}
