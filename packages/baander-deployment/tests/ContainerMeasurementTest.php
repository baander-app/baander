<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Deployment\Profiles\ContainerMeasurement;
use Baander\Images\Inventory\Collector;
use PHPUnit\Framework\TestCase;

final class ContainerMeasurementTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-container-measurement-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/cgroup', 0700, true);
        mkdir($this->root . '/proc/self', 0700, true);
        mkdir($this->root . '/receipts', 0700);
        file_put_contents($this->root . '/proc/self/cgroup', "0::/\n");
        foreach (['memory.current' => '100', 'memory.peak' => '120', 'memory.max' => 'max', 'memory.swap.current' => '0',
            'memory.swap.max' => 'max', 'memory.events' => "low 0\nhigh 0\nmax 0\noom 0\noom_kill 0\n", 'pids.current' => '2', 'pids.max' => 'max'] as $file => $contents) {
            file_put_contents($this->root . '/cgroup/' . $file, $contents);
        }
    }

    protected function tearDown(): void
    {
        Collector::remove($this->root);
    }

    public function testAKernelWithoutTheSwapPeakCounterOnAHostWithoutSwapMeasuresAZeroPeak(): void
    {
        $this->meminfo(0);
        $measurement = $this->measure();
        self::assertSame([], $measurement['errors']);
        self::assertSame(0, $measurement['cgroup']['swapPeakBytes']);
        self::assertSame('no-swap-device', $measurement['cgroup']['swapPeakSource']);
    }

    public function testAMissingSwapPeakCounterOnAHostWithSwapStaysAnError(): void
    {
        $this->meminfo(1024);
        $measurement = $this->measure();
        self::assertContains('missing-memory.swap.peak', $measurement['errors']);
        self::assertNull($measurement['cgroup']['swapPeakBytes']);
    }

    public function testAKernelSwapPeakCounterIsReadWhereverItExists(): void
    {
        $this->meminfo(0);
        file_put_contents($this->root . '/cgroup/memory.swap.peak', '0');
        $measurement = $this->measure();
        self::assertSame([], $measurement['errors']);
        self::assertSame('kernel', $measurement['cgroup']['swapPeakSource']);
    }

    private function meminfo(int $swapKilobytes): void
    {
        file_put_contents($this->root . '/proc/meminfo', "MemTotal: 4096 kB\nSwapTotal: " . $swapKilobytes . " kB\nSwapFree: " . $swapKilobytes . " kB\n");
    }

    /** @return array<string,mixed> The measurement the bootstrap reports on exit. */
    private function measure(): array
    {
        $prepared = ContainerMeasurement::prepare(['directory' => $this->root . '/receipts', 'namespace' => 'fixture', 'boot_id' => 'owner'], 'probe', 'sha256:' . str_repeat('a', 64));
        $bootstrap = str_replace(['/sys/fs/cgroup', '/proc/'], [$this->root . '/cgroup', $this->root . '/proc/'], $prepared['bootstrap']);
        $process = proc_open([PHP_BINARY, '-r', $bootstrap], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        self::assertSame(1, preg_match('/^BAANDER_OPERATOR_MEASURE_V1:[^:]+:(.+)$/m', $stderr, $match), $stderr);
        $measurement = json_decode($match[1], true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($measurement);
        return $measurement;
    }
}
