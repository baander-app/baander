<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\DevQualification\Fixtures\Qualification\HostSampler;
use Baander\Images\Inventory\Collector;
use PHPUnit\Framework\TestCase;

final class QualificationMeasurementTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-qualification-sample-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/proc/pressure', 0700, true);
        mkdir($this->root . '/cgroup/service', 0700, true);
        file_put_contents($this->root . '/proc/meminfo', "MemTotal: 4096 kB\nMemAvailable: 2048 kB\nSwapTotal: 1024 kB\nSwapFree: 1000 kB\n");
        file_put_contents($this->root . '/proc/vmstat', "pswpin 2\npswpout 3\n");
        file_put_contents($this->root . '/proc/pressure/memory', "some avg10=0.10 avg60=0.20 avg300=0.30 total=42\nfull avg10=0.00 avg60=0.01 avg300=0.02 total=4\n");
        foreach (['memory.current' => '100', 'memory.peak' => '120', 'memory.max' => 'max', 'memory.swap.current' => '7', 'memory.swap.peak' => '9', 'memory.swap.max' => '50', 'memory.events' => "low 0\nhigh 1\nmax 0\noom 0\noom_kill 0\n", 'pids.current' => '2', 'pids.max' => '30', 'cgroup.procs' => "41\n"] as $file => $contents) {
            file_put_contents($this->root . '/cgroup/service/' . $file, $contents);
        }
        $this->process(41, 'ffmpeg', '/usr/bin/ffmpeg', "ffmpeg\0-i\0/media/a.mp4\0-c\0copy\0out.mkv\0", threads: 2);
    }

    protected function tearDown(): void
    {
        Collector::remove($this->root);
    }

    public function testOneTimestampDeduplicatesAliasedCgroupsAndProcesses(): void
    {
        $sampler = new HostSampler($this->root . '/proc', $this->root . '/cgroup');
        $sample = $sampler->capture(100.5, 0, ['web' => ['pid' => 41, 'cgroup' => '/service'], 'observer' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame(100.5, $sample['monotonic']);
        self::assertSame(4096 * 1024, $sample['host']['memTotalBytes']);
        self::assertSame(2048 * 1024, $sample['host']['memAvailableBytes']);
        self::assertSame(3, $sample['host']['vmstat']['pswpout']);
        self::assertSame(42, $sample['host']['memoryPressure']['some']['total']);
        self::assertCount(1, $sample['cgroups']);
        $group = array_values($sample['cgroups'])[0];
        self::assertSame(['web', 'observer'], $group['roles']);
        self::assertSame('max', $group['memoryMaxBytes']);
        self::assertSame(7, $group['swapCurrentBytes']);
        self::assertCount(1, $sample['processes']);
        self::assertSame(1, $sample['nativeProcessCount']);
        self::assertSame([], $sample['missing']);
        $sampler->append($this->root . '/samples.jsonl', $sample);
        $sampleLine = trim(file_get_contents($this->root . '/samples.jsonl'));
        self::assertSame($sample, json_decode($sampleLine, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testHostMemoryReadsTotalMemoryAndSwapFromMeminfo(): void
    {
        $sampler = new HostSampler($this->root . '/proc', $this->root . '/cgroup');
        self::assertSame(['memTotalBytes' => 4096 * 1024, 'swapTotalBytes' => 1024 * 1024], $sampler->memory());
        file_put_contents($this->root . '/proc/meminfo', "MemTotal: 4096 kB\nMemAvailable: 2048 kB\n");
        self::assertSame(['memTotalBytes' => 4096 * 1024, 'swapTotalBytes' => null], $sampler->memory());
    }

    public function testEveryProcessCarriesItsProportionalMemoryCommandLineAndCgroup(): void
    {
        $this->process(77, 'dockerd', '/usr/bin/dockerd', "/usr/bin/dockerd\0-H\0fd://\0", parent: 1, cgroup: '/system.slice/docker.service');
        mkdir($this->root . '/proc/2');
        file_put_contents($this->root . '/proc/2/stat', '2 (kthreadd) S ' . implode(' ', array_fill(0, 18, '0')) . ' 1 0');
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['execution' => ['pid' => 41, 'cgroup' => '/service']]);
        $service = $sample['processes']['41:999'];
        $memory = ['rssBytes' => 9216 * 1024, 'pssBytes' => 8192 * 1024, 'pssAnonBytes' => 6144 * 1024, 'pssShmemBytes' => 1024 * 1024];
        self::assertSame($memory, array_intersect_key($service, $memory));
        self::assertSame('ffmpeg -i /media/a.mp4 -c copy out.mkv', $service['command']);
        self::assertSame(['execution'], $service['roles']);
        self::assertSame('/service', $service['cgroup']);
        self::assertNull($service['libraries']);
        self::assertSame(['77:999'], array_keys($sample['hostProcesses']));
        $daemon = $sample['hostProcesses']['77:999'];
        self::assertSame('/system.slice/docker.service', $daemon['cgroup']);
        self::assertSame([], $daemon['roles']);
        self::assertSame(1, $daemon['ppid']);
        self::assertSame('/usr/bin/dockerd -H fd://', $daemon['command']);
        self::assertSame(8192 * 1024, $daemon['pssBytes']);
        self::assertSame(1, $sample['nativeProcessCount']);
        self::assertSame([], $sample['missing']);
    }

    public function testACommandLineThatChangesBetweenSamplesIsRecordedWithEach(): void
    {
        $this->process(42, 'postgres', '/usr/lib/postgresql/18/bin/postgres', "postgres: baander baander 172.18.0.5(53416) idle\0\0\0");
        file_put_contents($this->root . '/cgroup/service/cgroup.procs', "41\n42\n");
        $sampler = new HostSampler($this->root . '/proc', $this->root . '/cgroup');
        $roles = ['postgres' => ['pid' => 41, 'cgroup' => '/service']];
        $first = $sampler->capture(1, 0, $roles);
        file_put_contents($this->root . '/proc/42/cmdline', "postgres: baander baander 172.18.0.5(53416) SELECT\0\0\0");
        $second = $sampler->capture(1.5, 1, $roles);
        self::assertSame('postgres: baander baander 172.18.0.5(53416) idle', $first['processes']['42:999']['command']);
        self::assertSame('postgres: baander baander 172.18.0.5(53416) SELECT', $second['processes']['42:999']['command']);
    }

    public function testPostgresProcessesRecordWhetherTheirMapNamesGroongaOrTheJitProvider(): void
    {
        $this->process(42, 'postgres', '/usr/lib/postgresql/18/bin/postgres', "postgres: baander baander 172.18.0.5(53416) idle\0");
        file_put_contents($this->root . '/cgroup/service/cgroup.procs', "41\n42\n");
        $maps = "7f0000000000-7f0000001000 r-xp 00000000 00:2a 17 /usr/lib/postgresql/18/lib/pgroonga.so\n"
            . "7f0000002000-7f0000003000 r-xp 00000000 00:2a 18 /usr/lib/x86_64-linux-gnu/libgroonga.so.0.0.0\n";
        file_put_contents($this->root . '/proc/42/maps', $maps);
        $sampler = new HostSampler($this->root . '/proc', $this->root . '/cgroup');
        $roles = ['postgres' => ['pid' => 41, 'cgroup' => '/service']];
        self::assertSame(['groonga' => true, 'llvmjit' => false], $sampler->capture(1, 0, $roles)['processes']['42:999']['libraries']);
        file_put_contents($this->root . '/proc/42/maps', "7f0000004000-7f0000005000 r-xp 00000000 00:2a 19 /usr/lib/postgresql/18/lib/llvmjit.so\n");
        self::assertSame(['groonga' => true, 'llvmjit' => true], $sampler->capture(1.5, 1, $roles)['processes']['42:999']['libraries'], 'A mapped library stays loaded until the process exits.');
        unlink($this->root . '/proc/42/maps');
        self::assertSame(['groonga' => true, 'llvmjit' => true], $sampler->capture(2, 2, $roles)['processes']['42:999']['libraries'], 'Both found, the map is not read again.');
        self::assertNull($sampler->capture(2.5, 3, $roles)['processes']['41:999']['libraries']);
    }

    public function testProcessesTheHarnessStartedCarryItsLabel(): void
    {
        $this->process(42, 'php', '/usr/local/bin/php', "php\0bin/console\0app:server:stats\0", environment: "PATH=/usr/bin\0" . HostSampler::HARNESS_VARIABLE . "=probe\0");
        $this->process(43, 'psql', '/usr/bin/psql', "psql\0", environment: HostSampler::HARNESS_VARIABLE . "=unknown\0");
        $this->process(77, 'php', '/usr/local/bin/php', "php\0-r\0observe\0", cgroup: '/system.slice/docker-0.scope', environment: HostSampler::HARNESS_VARIABLE . '=observer');
        file_put_contents($this->root . '/cgroup/service/cgroup.procs', "41\n42\n43\n");
        $sampler = new HostSampler($this->root . '/proc', $this->root . '/cgroup');
        $sample = $sampler->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame('probe', $sample['processes']['42:999']['harness']);
        self::assertNull($sample['processes']['43:999']['harness']);
        self::assertNull($sample['processes']['41:999']['harness']);
        self::assertSame('observer', $sample['hostProcesses']['77:999']['harness']);
        // runc's init process becomes the command in place; its executable changes, so the label is read again.
        file_put_contents($this->root . '/proc/43/environ', HostSampler::HARNESS_VARIABLE . "=workload\0");
        self::assertNull($sampler->capture(1.5, 1, ['web' => ['pid' => 41, 'cgroup' => '/service']])['processes']['43:999']['harness']);
        unlink($this->root . '/proc/43/exe');
        symlink('/usr/bin/psql-16', $this->root . '/proc/43/exe');
        self::assertSame('workload', $sampler->capture(2, 2, ['web' => ['pid' => 41, 'cgroup' => '/service']])['processes']['43:999']['harness']);
    }

    public function testDockerArgumentsMarkOnlyAKnownHarnessPurpose(): void
    {
        self::assertSame(['--env', 'BAANDER_QUALIFICATION_HARNESS=probe'], HostSampler::harnessLabel('probe'));
        $this->expectException(\InvalidArgumentException::class);
        HostSampler::harnessLabel('deployment');
    }

    public function testTelemetryGapsOfAProcessOutsideTheRolesAreNeverMissing(): void
    {
        $this->process(77, 'containerd-shim', '/usr/bin/containerd-shim-runc-v2', "containerd-shim-runc-v2\0");
        unlink($this->root . '/proc/77/smaps_rollup');
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame([], $sample['hostProcesses']);
        self::assertSame([], $sample['missing']);
    }

    public function testARunningServiceProcessWithoutItsMemoryRollupIsMissingTelemetry(): void
    {
        unlink($this->root . '/proc/41/smaps_rollup');
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame(['process:41/smaps_rollup'], $sample['missing']);
        self::assertNull($sample['processes']['41:999']['pssBytes']);
    }

    public function testAuditedNativeExecutableKeepsItsConcurrencyClassification(): void
    {
        unlink($this->root . '/proc/41/exe');
        symlink('/usr/bin/ffmpeg.qualification-real', $this->root . '/proc/41/exe');
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['execution' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame(1, $sample['nativeProcessCount']);
        self::assertSame(2, $sample['nativeThreadCount']);
    }

    public function testKernelCounterNamesMayContainDigits(): void
    {
        file_put_contents($this->root . '/proc/vmstat', "pswpin 2\npswpout 3\npgalloc_dma32 512\nallocstall_dma32 0\npgskip_dma32 0\ndirect_map_level2_splits 31\ndirect_map_level3_splits 0\n");
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, []);
        self::assertSame([], $sample['missing']);
        self::assertSame(['pswpin' => 2, 'pswpout' => 3], $sample['host']['vmstat']);
    }

    public function testDigitBearingCounterNamesStillRequireIntegerValues(): void
    {
        file_put_contents($this->root . '/proc/vmstat', "pswpin 2\npswpout 3\npgalloc_dma32 invalid\n");
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, []);
        self::assertContains('counter:malformed', $sample['missing']);
    }

    public function testMissingTelemetryIsRetainedAsMissingInsteadOfZero(): void
    {
        unlink($this->root . '/cgroup/service/memory.events');
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertContains('cgroup:/service/memory.events', $sample['missing']);
        self::assertNull(array_values($sample['cgroups'])[0]['memoryEvents']);
    }

    public function testAKernelWithoutTheSwapPeakCounterOnAHostWithoutSwapSamplesAZeroPeak(): void
    {
        file_put_contents($this->root . '/proc/meminfo', "MemTotal: 4096 kB\nMemAvailable: 2048 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n");
        unlink($this->root . '/cgroup/service/memory.swap.peak');
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame([], $sample['missing']);
        $group = array_values($sample['cgroups'])[0];
        self::assertSame(0, $group['swapPeakBytes']);
        self::assertSame('no-swap-device', $group['swapPeakSource']);
    }

    public function testAMissingSwapPeakCounterOnAHostWithSwapStaysMissing(): void
    {
        unlink($this->root . '/cgroup/service/memory.swap.peak');
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertContains('cgroup:/service/memory.swap.peak', $sample['missing']);
        self::assertNull(array_values($sample['cgroups'])[0]['swapPeakBytes']);
    }

    public function testAncestorCgroupsCannotBeCountedAlongsideDescendants(): void
    {
        $this->expectExceptionMessage('overlap');
        new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['parent' => ['pid' => 41, 'cgroup' => '/'], 'child' => ['pid' => 41, 'cgroup' => '/service']]);
    }

    public function testTransientChildExitIsRetainedWithoutMisclassifyingTheRootService(): void
    {
        file_put_contents($this->root . '/cgroup/service/cgroup.procs', "41\n42\n");
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame([42], $sample['exitedDuringCapture']);
        self::assertSame([], $sample['missing']);
    }

    public function testExitedNativeChildDoesNotCreateAFalseTelemetryFailure(): void
    {
        file_put_contents($this->root . '/cgroup/service/cgroup.procs', "41\n42\n");
        mkdir($this->root . '/proc/42');
        file_put_contents($this->root . '/proc/42/stat', '42 (ffmpeg) Z ' . implode(' ', array_fill(0, 18, '0')) . ' 1000 0');
        file_put_contents($this->root . '/proc/42/status', "Name:\tffmpeg\nThreads:\t1\n");
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame([42], $sample['exitedDuringCapture']);
        self::assertSame([], $sample['missing']);
    }

    public function testChildWhoseKernelExitHasStartedIsNotMissingTelemetry(): void
    {
        file_put_contents($this->root . '/cgroup/service/cgroup.procs', "41\n42\n");
        mkdir($this->root . '/proc/42');
        $fields = array_fill(0, 18, '0');
        $fields[5] = (string) 0x400004;
        file_put_contents($this->root . '/proc/42/stat', '42 (postgres) R ' . implode(' ', $fields) . ' 1000 0');
        file_put_contents($this->root . '/proc/42/status', "Name:\tpostgres\nState:\tR (running)\nThreads:\t1\n");
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['postgres' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame([42], $sample['exitedDuringCapture']);
        self::assertSame([], $sample['missing']);
    }

    public function testRunningChildWithoutExecutableRemainsMissingTelemetry(): void
    {
        file_put_contents($this->root . '/cgroup/service/cgroup.procs', "41\n42\n");
        mkdir($this->root . '/proc/42');
        file_put_contents($this->root . '/proc/42/stat', '42 (postgres) R ' . implode(' ', array_fill(0, 18, '0')) . ' 1000 0');
        file_put_contents($this->root . '/proc/42/smaps_rollup', self::rollup());
        file_put_contents($this->root . '/proc/42/cmdline', "postgres\0");
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['postgres' => ['pid' => 41, 'cgroup' => '/service']]);
        self::assertSame([], $sample['exitedDuringCapture']);
        self::assertSame(['process:42/exe'], $sample['missing']);
    }

    public function testMissingRootServiceIsMissingTelemetry(): void
    {
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, ['web' => ['pid' => 42, 'cgroup' => '/service']]);
        self::assertContains('process:42/stat', $sample['missing']);
    }

    public function testColdStartupAllowsAnEmptyServiceMap(): void
    {
        $sample = new HostSampler($this->root . '/proc', $this->root . '/cgroup')->capture(1, 0, []);
        self::assertSame([], $sample['cgroups']);
        self::assertSame([], $sample['missing']);
    }

    /** A process directory as the kernel presents it: the fields the sampler reads, nothing else. */
    private function process(int $pid, string $name, string $executable, string $command, int $threads = 1, int $parent = 0, string $cgroup = '/service', string $environment = ''): void
    {
        $fields = array_fill(0, 18, '0');
        $fields[0] = (string) $parent;
        $fields[16] = (string) $threads;
        mkdir($this->root . '/proc/' . $pid);
        file_put_contents($this->root . '/proc/' . $pid . '/stat', $pid . ' (' . $name . ') S ' . implode(' ', $fields) . ' 999 0');
        file_put_contents($this->root . '/proc/' . $pid . '/smaps_rollup', self::rollup());
        file_put_contents($this->root . '/proc/' . $pid . '/cmdline', $command);
        file_put_contents($this->root . '/proc/' . $pid . '/cgroup', '0::' . $cgroup . "\n");
        file_put_contents($this->root . '/proc/' . $pid . '/environ', $environment);
        symlink($executable, $this->root . '/proc/' . $pid . '/exe');
    }

    private static function rollup(): string
    {
        return "55ed1096d000-7ffde8fef000 ---p 00000000 00:00 0                          [rollup]\nRss:                9216 kB\nPss:                8192 kB\n"
            . "Pss_Dirty:          6144 kB\nPss_Anon:           6144 kB\nPss_File:           1024 kB\nPss_Shmem:          1024 kB\n";
    }
}
