<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Qualification;

/**
 * Host and cgroup counters share one sampling clock; process memory is never added to cgroup memory.
 * Every userland process is recorded with its proportional set size and its current command line:
 * those in the mapped roles' cgroups under `processes`, every other one under `hostProcesses`.
 */
final class HostSampler
{
    public const int MAX_LINE_BYTES = 1048576;
    /** Environment variable that marks a process the harness started; its value names the purpose. */
    public const string HARNESS_VARIABLE = 'BAANDER_QUALIFICATION_HARNESS';
    private const array HARNESS_PURPOSES = ['observer', 'probe', 'workload'];
    private const int MAX_PROCESSES = 4096;
    private const int MAX_FILE_BYTES = 131072;
    private const int MAX_MAPS_BYTES = 1048576;
    private const int MAX_COMMAND_BYTES = 4096;
    /** Kernel task flag set once a process has entered exit and released its memory map. */
    private const int PF_EXITING = 0x4;
    private const array NATIVE_EXECUTABLES = ['ffmpeg', 'ffprobe', 'ffmpeg.qualification-real', 'ffprobe.qualification-real'];
    /** Mapped objects that show a PostgreSQL process has loaded PGroonga's library or the JIT provider. */
    private const array POSTGRES_LIBRARIES = ['groonga' => 'libgroonga', 'llvmjit' => 'llvmjit'];
    /** @var list<string> */
    private array $missing = [];
    /**
     * Facts read once per process image, keyed by PID, start time and executable, so an exec reads them again.
     *
     * @var array<string,array{harness:?string,cgroup:?string,libraries:array<string,bool>}>
     */
    private array $images = [];
    /** @var array<string,true> */
    private array $seen = [];

    public function __construct(private readonly string $procRoot = '/proc', private readonly string $cgroupRoot = '/sys/fs/cgroup') {}

    /**
     * Docker arguments that mark an exec or a container as the harness's own: the observer, a read-only
     * probe, or a workload command that drives the application.
     *
     * @return list<string>
     */
    public static function harnessLabel(string $purpose): array
    {
        if (!in_array($purpose, self::HARNESS_PURPOSES, true)) {
            throw new \InvalidArgumentException('Unknown harness process purpose.');
        }
        return ['--env', self::HARNESS_VARIABLE . '=' . $purpose];
    }

    /** @param array<string,array{pid:int,cgroup:string}> $roles
     * @return array<string,mixed>
     */
    public function capture(float $monotonic, int $sequence, array $roles): array
    {
        if (!is_finite($monotonic) || $monotonic < 0 || $sequence < 0) {
            throw new \InvalidArgumentException('Sample clock and sequence must be non-negative.');
        }
        $started = hrtime(true);
        if (count($roles) > 512) {
            throw new \InvalidArgumentException('Role mapping exceeds its bounded capacity.');
        }
        $this->missing = [];
        $this->seen = [];
        $meminfo = $this->keyValues($this->read($this->procRoot . '/meminfo', 'host:meminfo'), true);
        $vmstat = $this->keyValues($this->read($this->procRoot . '/vmstat', 'host:vmstat'));
        $host = [
            'memTotalBytes' => $this->required($meminfo, 'MemTotal', 'host:meminfo'),
            'memAvailableBytes' => $this->required($meminfo, 'MemAvailable', 'host:meminfo'),
            'swapTotalBytes' => $this->required($meminfo, 'SwapTotal', 'host:meminfo'),
            'swapFreeBytes' => $this->required($meminfo, 'SwapFree', 'host:meminfo'),
            'vmstat' => ['pswpin' => $this->required($vmstat, 'pswpin', 'host:vmstat'), 'pswpout' => $this->required($vmstat, 'pswpout', 'host:vmstat')],
            'memoryPressure' => $this->pressure($this->read($this->procRoot . '/pressure/memory', 'host:pressure/memory')),
        ];
        $paths = [];
        foreach ($roles as $role => $record) {
            self::validateMapping($role, $record);
            $path = '/' . trim($record['cgroup'], '/');
            $cgroupPrefix = rtrim($this->cgroupRoot, '/');
            if ($path === $cgroupPrefix) {
                $path = '/';
            }
            if (str_starts_with($path, $cgroupPrefix . '/')) {
                $path = substr($path, strlen($cgroupPrefix));
            }
            foreach ($paths as $other) {
                if ($path !== $other && ($path === '/' || $other === '/' || str_starts_with($path, $other . '/') || str_starts_with($other, $path . '/'))) {
                    throw new \InvalidArgumentException('Mapped cgroups overlap; parent and child counters cannot be summed.');
                }
            }
            $paths[$role] = $path;
        }
        $groups = [];
        $processRoles = [];
        $groupPids = [];
        $rootPids = array_column($roles, 'pid');
        foreach ($roles as $role => $record) {
            $path = $paths[$role];
            $directory = rtrim($this->cgroupRoot, '/') . $path;
            $stat = @stat($directory);
            if ($stat === false) {
                $this->missing[] = 'cgroup:' . $path;
                continue;
            }
            $identity = $stat['dev'] . ':' . $stat['ino'];
            $processRoles[$record['pid']][] = $role;
            if (isset($groups[$identity])) {
                $groups[$identity]['roles'][] = $role;
                foreach ($groupPids[$identity] as $pid) {
                    $processRoles[$pid][] = $role;
                }
                continue;
            }
            $group = ['path' => $path, 'roles' => [$role], 'swapPeakSource' => 'kernel'];
            foreach (['memory.current' => 'memoryCurrentBytes', 'memory.peak' => 'memoryPeakBytes', 'memory.max' => 'memoryMaxBytes',
                'memory.swap.current' => 'swapCurrentBytes', 'memory.swap.peak' => 'swapPeakBytes', 'memory.swap.max' => 'swapMaxBytes',
                'pids.current' => 'pidsCurrent', 'pids.max' => 'pidsMax'] as $file => $key) {
                // Linux before 6.5 has no memory.swap.peak; a host without a swap device cannot swap, so its peak is 0.
                if ($file === 'memory.swap.peak' && $host['swapTotalBytes'] === 0 && !file_exists($directory . '/' . $file)) {
                    $group[$key] = 0;
                    $group['swapPeakSource'] = 'no-swap-device';
                    continue;
                }
                $raw = $this->read($directory . '/' . $file, 'cgroup:' . $path . '/' . $file);
                $value = $raw === null ? null : trim($raw);
                if ($value !== null && $value !== 'max' && !ctype_digit($value)) {
                    $this->missing[] = 'cgroup:' . $path . '/' . $file . ':malformed';
                    $value = null;
                }
                $group[$key] = $value === null || $value === 'max' ? $value : (int) $value;
            }
            $events = $this->read($directory . '/memory.events', 'cgroup:' . $path . '/memory.events');
            $group['memoryEvents'] = $events === null ? null : $this->keyValues($events);
            foreach (['oom', 'oom_kill'] as $counter) {
                $this->required($group['memoryEvents'] ?? [], $counter, 'cgroup:' . $path . '/memory.events');
            }
            $groupPids[$identity] = [];
            $pids = $this->read($directory . '/cgroup.procs', 'cgroup:' . $path . '/cgroup.procs');
            foreach (preg_split('/\s+/', trim($pids ?? ''), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $pid) {
                if (!ctype_digit($pid) || (int) $pid <= 0) {
                    $this->missing[] = 'cgroup:' . $path . '/cgroup.procs:malformed';
                    continue;
                }
                $processRoles[(int) $pid][] = $role;
                $groupPids[$identity][] = (int) $pid;
                if (count($processRoles) > self::MAX_PROCESSES) {
                    throw new \RuntimeException('Process observation exceeds its bounded capacity.');
                }
            }
            $groups[$identity] = $group;
        }
        $processes = [];
        $nativeCount = 0;
        $nativeThreads = 0;
        $exitedDuringCapture = [];
        foreach ($processRoles as $pid => $owners) {
            $before = count($this->missing);
            $process = $this->process($pid, $owners |> array_unique(...) |> array_values(...));
            if (!in_array($pid, $rootPids, true) && (!is_dir(rtrim($this->procRoot, '/') . '/' . $pid) || ($process['exiting'] ?? false))) {
                $this->missing = array_slice($this->missing, 0, $before);
                $exitedDuringCapture[] = $pid;
                continue;
            }
            if (in_array($pid, $rootPids, true) && ($process['exiting'] ?? false)) {
                $this->missing[] = 'process:' . $pid . '/exited';
            }
            if ($process === null) {
                continue;
            }
            $processes[$pid . ':' . $process['startTicks']] = $process;
            if ($process['native']) {
                ++$nativeCount;
                $nativeThreads += $process['threads'];
            }
        }
        $hostProcesses = $this->hostProcesses($processRoles, count($processes));
        $this->images = array_intersect_key($this->images, $this->seen);
        return ['version' => 1, 'sequence' => $sequence, 'monotonic' => $monotonic, 'host' => $host,
            'captureWindowSeconds' => (hrtime(true) - $started) / 1e9, 'exitedDuringCapture' => $exitedDuringCapture,
            'cgroups' => $groups, 'processes' => $processes, 'hostProcesses' => $hostProcesses, 'nativeProcessCount' => $nativeCount, 'nativeThreadCount' => $nativeThreads,
            'missing' => array_values(array_unique($this->missing))];
    }

    /** The whole-host memory and swap sizes; a missing counter reads as null.
     * @return array{memTotalBytes:?int,swapTotalBytes:?int}
     */
    public function memory(): array
    {
        $this->missing = [];
        $meminfo = $this->keyValues($this->read($this->procRoot . '/meminfo', 'host:meminfo'), true);
        return ['memTotalBytes' => $meminfo['MemTotal'] ?? null, 'swapTotalBytes' => $meminfo['SwapTotal'] ?? null];
    }

    /** @param array<string,mixed> $sample */
    public function append(string $path, array $sample): void
    {
        $line = json_encode($sample, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        if (strlen($line) > self::MAX_LINE_BYTES) {
            throw new \RuntimeException('Sample exceeds bounded JSONL record size.');
        }
        $stream = @fopen($path, 'ab');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open measurement output.');
        }
        try {
            if (!flock($stream, LOCK_EX) || fwrite($stream, $line) !== strlen($line) || !fflush($stream)) {
                throw new \RuntimeException('Cannot append complete measurement sample.');
            }
        } finally {
            fclose($stream);
        }
    }

    private static function validateMapping(mixed $role, mixed $record): void
    {
        if (!is_string($role) || $role === '' || !is_array($record) || !is_int($record['pid'] ?? null) || $record['pid'] <= 0
            || !is_string($record['cgroup'] ?? null) || str_contains($record['cgroup'], "\0")
            || in_array('..', explode('/', $record['cgroup']), true)) {
            throw new \InvalidArgumentException('Role mapping requires a name, positive host PID and safe cgroup path.');
        }
    }

    /** A read failure is missing telemetry only when it carries a label. */
    private function read(string $path, ?string $label, int $limit = self::MAX_FILE_BYTES): ?string
    {
        $raw = @file_get_contents($path, length: $limit + 1);
        if ($raw === false || strlen($raw) > $limit) {
            if ($label !== null) {
                $this->missing[] = $label;
            }
            return null;
        }
        return $raw;
    }

    /** @return array<string,int> */
    private function keyValues(?string $raw, bool $kilobytes = false): array
    {
        $values = [];
        foreach (explode("\n", $raw ?? '') as $line) {
            if ($line === '') {
                continue;
            }
            $pattern = $kilobytes ? '/^([A-Za-z_][A-Za-z0-9_]*):\s+([0-9]+) kB$/' : '/^([A-Za-z_][A-Za-z0-9_]*)\s+([0-9]+)$/';
            if (preg_match($pattern, trim($line), $matches) === 1) {
                $values[$matches[1]] = (int) $matches[2] * ($kilobytes ? 1024 : 1);
            } elseif (!$kilobytes) {
                $this->missing[] = 'counter:malformed';
            }
        }
        return $values;
    }

    /** @param array<string,int> $values */
    private function required(array $values, string $key, string $label): ?int
    {
        if (!array_key_exists($key, $values)) {
            $this->missing[] = $label . ':' . $key;
            return null;
        }
        return $values[$key];
    }

    /** @return array<string,array<string,int|float>> */
    private function pressure(?string $raw): array
    {
        $result = [];
        foreach (explode("\n", $raw ?? '') as $line) {
            if (preg_match('/^(some|full) avg10=([0-9]+\.[0-9]+) avg60=([0-9]+\.[0-9]+) avg300=([0-9]+\.[0-9]+) total=([0-9]+)$/', trim($line), $match) === 1) {
                $result[$match[1]] = ['avg10' => (float) $match[2], 'avg60' => (float) $match[3], 'avg300' => (float) $match[4], 'total' => (int) $match[5]];
            }
        }
        if (count($result) !== 2) {
            $this->missing[] = 'host:pressure/memory:malformed';
        }
        return $result;
    }

    /**
     * Every process outside the mapped roles. Telemetry of these is evidence only, never missing; a
     * process without a readable executable, such as a kernel thread, is not sampled.
     *
     * @param array<int,list<string>> $mapped
     * @return array<string,array<string,mixed>>
     */
    private function hostProcesses(array $mapped, int $recorded): array
    {
        $processes = [];
        foreach (scandir($this->procRoot) ?: [] as $entry) {
            if (!ctype_digit($entry) || isset($mapped[(int) $entry])) {
                continue;
            }
            $process = $this->process((int) $entry, [], false);
            if ($process === null) {
                continue;
            }
            if ($recorded + count($processes) >= self::MAX_PROCESSES) {
                throw new \RuntimeException('Process observation exceeds its bounded capacity.');
            }
            $processes[$entry . ':' . $process['startTicks']] = $process;
        }
        return $processes;
    }

    /** @param list<string> $roles
     * @return array<string,mixed>|null
     */
    private function process(int $pid, array $roles, bool $required = true): ?array
    {
        $directory = rtrim($this->procRoot, '/') . '/' . $pid;
        $label = $required ? 'process:' . $pid : null;
        // Read the state last. The kernel drops the executable link and the memory map when exit begins, so
        // a failed read is classified by the state read afterwards: an exiting, zombie or vanished process is
        // exited during capture; a running process without them is missing telemetry.
        $executable = @readlink($directory . '/exe');
        if ($executable === false && !$required) {
            return null;
        }
        $memory = $this->rollup($this->read($directory . '/smaps_rollup', $label === null ? null : $label . '/smaps_rollup'), $label);
        $command = $this->read($directory . '/cmdline', $label === null ? null : $label . '/cmdline');
        $raw = $this->read($directory . '/stat', $label === null ? null : $label . '/stat');
        $stat = $raw === null ? null : self::processStat($raw);
        if ($stat === null) {
            if ($required) {
                $this->missing[] = 'process:' . $pid . '/stat:malformed';
            }
            return null;
        }
        $exiting = $stat['state'] === 'Z' || ($stat['flags'] & self::PF_EXITING) !== 0;
        if (!$required && ($exiting || $memory === null)) {
            return null;
        }
        if ($executable === false) {
            $this->missing[] = 'process:' . $pid . '/exe';
        }
        $image = $this->image($directory, $pid . ':' . $stat['startTicks'] . ':' . ($executable ?: ''));
        $native = in_array(basename($executable ?: $stat['name']), self::NATIVE_EXECUTABLES, true);
        if ($command !== null) {
            $command = str_replace("\0", ' ', rtrim($command, "\0"));
            // FFmpeg's arguments classify its work, so they stay whole.
            $command = $native ? $command : substr($command, 0, self::MAX_COMMAND_BYTES);
        }
        return ['pid' => $pid, 'ppid' => $stat['ppid'], 'startTicks' => $stat['startTicks'], 'state' => $stat['state'], 'exiting' => $exiting,
            'roles' => $roles, 'cgroup' => $image['cgroup'], 'harness' => $image['harness'], 'name' => $stat['name'], 'executable' => $executable ?: null,
            'threads' => $stat['threads'], 'rssBytes' => $memory['rssBytes'] ?? null, 'pssBytes' => $memory['pssBytes'] ?? null,
            'pssAnonBytes' => $memory['pssAnonBytes'] ?? null, 'pssShmemBytes' => $memory['pssShmemBytes'] ?? null, 'native' => $native, 'command' => $command,
            'libraries' => basename($executable ?: '') === 'postgres' ? $this->libraries($directory, $pid . ':' . $stat['startTicks'] . ':' . $executable) : null];
    }

    /** @return array{rssBytes:int,pssBytes:int,pssAnonBytes:int,pssShmemBytes:int}|null */
    private function rollup(?string $raw, ?string $label): ?array
    {
        $values = $this->keyValues($raw, true);
        if (!isset($values['Rss'], $values['Pss'], $values['Pss_Anon'], $values['Pss_Shmem'])) {
            if ($raw !== null && $label !== null) {
                $this->missing[] = $label . '/smaps_rollup:malformed';
            }
            return null;
        }
        return ['rssBytes' => $values['Rss'], 'pssBytes' => $values['Pss'], 'pssAnonBytes' => $values['Pss_Anon'], 'pssShmemBytes' => $values['Pss_Shmem']];
    }

    /**
     * The harness label from the environment and the cgroup, read at first sight of each process image.
     *
     * @return array{harness:?string,cgroup:?string,libraries:array<string,bool>}
     */
    private function image(string $directory, string $key): array
    {
        $this->seen[$key] = true;
        if (!isset($this->images[$key])) {
            $environment = $this->read($directory . '/environ', null) ?? '';
            $cgroup = $this->read($directory . '/cgroup', null) ?? '';
            $label = '/(?:^|\0)' . self::HARNESS_VARIABLE . '=(' . implode('|', self::HARNESS_PURPOSES) . ')(?:\0|$)/';
            $this->images[$key] = [
                'harness' => preg_match($label, $environment, $match) === 1 ? $match[1] : null,
                'cgroup' => preg_match('/^0::(\/\S*)$/m', $cgroup, $match) === 1 ? $match[1] : null,
                'libraries' => array_fill_keys(array_keys(self::POSTGRES_LIBRARIES), false),
            ];
        }
        return $this->images[$key];
    }

    /**
     * Whether the memory map names each library. A loaded library stays mapped until the process exits,
     * so the map is read again only while one of them is still absent.
     *
     * @return array<string,bool>|null
     */
    private function libraries(string $directory, string $key): ?array
    {
        $found = $this->images[$key]['libraries'];
        if (!in_array(false, $found, true)) {
            return $found;
        }
        $maps = $this->read($directory . '/maps', null, self::MAX_MAPS_BYTES);
        if ($maps === null) {
            return null;
        }
        foreach (self::POSTGRES_LIBRARIES as $library => $name) {
            $found[$library] = $found[$library] || str_contains($maps, $name);
        }
        return $this->images[$key]['libraries'] = $found;
    }

    /** @return array{name:string,state:string,ppid:int,flags:int,threads:int,startTicks:int}|null */
    private static function processStat(string $raw): ?array
    {
        $open = strpos($raw, ' (');
        $close = strrpos($raw, ') ');
        if ($open === false || $close === false || $close < $open) {
            return null;
        }
        $afterCommand = substr($raw, $close + 2);
        $fields = preg_split('/\s+/', trim($afterCommand));
        if ($fields === false || !isset($fields[19])) {
            return null;
        }
        foreach ([1, 6, 17, 19] as $index) {
            if (!ctype_digit($fields[$index])) {
                return null;
            }
        }
        return ['name' => substr($raw, $open + 2, $close - $open - 2), 'state' => $fields[0], 'ppid' => (int) $fields[1],
            'flags' => (int) $fields[6], 'threads' => (int) $fields[17], 'startTicks' => (int) $fields[19]];
    }
}
