<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\PidNamespaceScan;
use PHPUnit\Framework\TestCase;

final class PidNamespaceScanTest extends TestCase
{
    private const string HELPER = '/var/www/html/bin/worker-lease-agent.php';

    private ?string $proc = null;

    protected function tearDown(): void
    {
        if ($this->proc === null) {
            return;
        }
        foreach (array_diff(scandir($this->proc) ?: [], ['.', '..']) as $entry) {
            $directory = $this->proc . '/' . $entry;
            foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $file) {
                unlink($directory . '/' . $file);
            }
            rmdir($directory);
        }
        rmdir($this->proc);
    }

    public function testTrackedTreesTheLeaseHelperExternalEntriesAndZombiesAreAccountedFor(): void
    {
        $scan = $this->scan([
            1 => [0, 'S', ['php', '/var/www/html/bin/worker-supervisor.php']],
            10 => [1, 'S', ['php', '/var/www/html/bin/worker-autoscaler.php']],
            11 => [1, 'S', ['php', '/var/www/html/bin/console', 'messenger:consume', 'scheduler', 'async']],
            12 => [11, 'R', ['php', '/var/www/html/bin/console', 'app:library:scan']],
            13 => [12, 'S', ['/usr/bin/ffprobe']],
            20 => [1, 'R', ['php', '-d', 'memory_limit=64M', self::HELPER, 'e30=']],
            21 => [1, 'Z', []],
            30 => [0, 'S', ['/bin/sh', '-c', 'php bin/worker-readiness.php']],
            31 => [30, 'R', ['php', 'bin/worker-readiness.php']],
        ]);

        self::assertSame([], $scan->untracked([10, 11]));
    }

    public function testADeadProcessIsNotCountedEvenWhereNothingAccountsForIt(): void
    {
        $scan = $this->scan([
            1 => [0, 'S', ['php', '/var/www/html/bin/worker-supervisor.php']],
            42 => [1, 'X', ['php', '/var/www/html/bin/worker-media-job.php']],
            43 => [42, 'X', []],
            44 => [1, 'S', ['php', '/var/www/html/bin/worker-media-job.php']],
        ]);

        self::assertSame([44], $scan->untracked([]));
    }

    public function testAChildOfPidOneThatHasNotYetCalledExecIsTheSupervisorsOwn(): void
    {
        // proc_open can return before the child's exec, so a lease helper may still show the supervisor's command line.
        $supervisor = ['php', '/var/www/html/bin/worker-supervisor.php', '--unit=control'];
        $scan = $this->scan([
            1 => [0, 'S', $supervisor],
            20 => [1, 'R', $supervisor],
            42 => [1, 'S', ['php', '/var/www/html/bin/worker-supervisor.php']],
        ]);

        self::assertSame([42], $scan->untracked([]));
    }

    public function testAnUntrackedDirectChildOfPidOneAndEverythingBeneathItAreLeftOver(): void
    {
        $scan = $this->scan([
            1 => [0, 'S', ['php', '/var/www/html/bin/worker-supervisor.php']],
            10 => [1, 'S', ['php', '/var/www/html/bin/worker-autoscaler.php']],
            42 => [1, 'S', ['php', '/var/www/html/bin/worker-media-job.php']],
            43 => [42, 'R', ['php', '/var/www/html/bin/worker-media-job.php']],
            40 => [1, 'D', ['php', '/var/www/html/bin/worker-media-job.php']],
        ]);

        self::assertSame([40, 42, 43], $scan->untracked([10]));
    }

    public function testOnlyADirectChildOfPidOneCountsAsTheLeaseHelper(): void
    {
        $scan = $this->scan([
            1 => [0, 'S', ['php', '/var/www/html/bin/worker-supervisor.php']],
            42 => [1, 'S', ['php', '/var/www/html/bin/worker-media-job.php']],
            43 => [42, 'S', ['php', self::HELPER, 'e30=']],
        ]);

        self::assertSame([42, 43], $scan->untracked([]));
    }

    public function testAProcessWhoseParentExitedDuringTheReadIsAnOrphanUnlessThatParentWasTracked(): void
    {
        $scan = $this->scan([
            1 => [0, 'S', ['php', '/var/www/html/bin/worker-supervisor.php']],
            50 => [49, 'S', ['php', '/var/www/html/bin/worker-media-job.php']],
            60 => [59, 'S', ['/usr/bin/ffprobe']],
        ]);

        self::assertSame([50], $scan->untracked([59]));
    }

    public function testAParentCycleFromATornReadIsNotAccountedFor(): void
    {
        $scan = $this->scan([
            1 => [0, 'S', ['php', '/var/www/html/bin/worker-supervisor.php']],
            70 => [71, 'S', ['php']],
            71 => [70, 'S', ['php']],
        ]);

        self::assertSame([70, 71], $scan->untracked([]));
    }

    public function testTheProcReaderParsesStatusAndArgumentsAndSkipsVanishedProcesses(): void
    {
        $this->proc = sys_get_temp_dir() . '/baander-proc-' . bin2hex(random_bytes(8));
        mkdir($this->proc, 0700);
        $this->process(1, '1 (php) S 0 1 1 0 -1 4194560', "php\0/var/www/html/bin/worker-supervisor.php\0");
        // A command name can hold spaces and parentheses; the fields that follow it decide.
        $this->process(42, '42 (media job) (x) S 1 42 42 0 -1 4194560', "php\0/var/www/html/bin/worker-media-job.php\0");
        $this->process(43, '43 (php) Z 1 43 43 0 -1 4194560', '');
        $this->process(44, '44 (php) R 1 44 44 0 -1 4194560', "php\0-d\0memory_limit=64M\0" . self::HELPER . "\0e30=\0");
        mkdir($this->proc . '/45', 0700);
        mkdir($this->proc . '/self', 0700);

        $scan = PidNamespaceScan::fromProc(self::HELPER, $this->proc);

        self::assertSame([42], $scan->untracked([]));
    }

    public function testAnUnreadableStatusLineConfirmsNothing(): void
    {
        $this->proc = sys_get_temp_dir() . '/baander-proc-' . bin2hex(random_bytes(8));
        mkdir($this->proc, 0700);
        $this->process(1, '1 (php) S 0 1 1 0 -1 4194560', "php\0");
        $this->process(42, '42 (php) S', "php\0");

        $this->expectException(\RuntimeException::class);
        PidNamespaceScan::fromProc(self::HELPER, $this->proc)->untracked([]);
    }

    public function testAMissingProcDirectoryConfirmsNothing(): void
    {
        $this->expectException(\RuntimeException::class);
        PidNamespaceScan::fromProc(self::HELPER, sys_get_temp_dir() . '/baander-proc-missing-' . bin2hex(random_bytes(8)))->untracked([]);
    }

    public function testTheProcReaderFollowsParentsAndStatesThroughTheKernelsProcessTable(): void
    {
        // A shell waits for its own child; another child, blocked on its input until that closes,
        // stays a zombie until proc_close reaps it.
        $shell = proc_open(['sh', '-c', 'sleep 30 & echo $!; wait'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $shellPipes);
        $exited = proc_open(['cat'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w']], $exitedPipes);
        self::assertIsResource($shell);
        self::assertIsResource($exited);
        $sleepPid = (int) fgets($shellPipes[1]);
        try {
            self::assertGreaterThan(1, $sleepPid);
            $shellPid = proc_get_status($shell)['pid'];
            $zombiePid = proc_get_status($exited)['pid'];
            fclose($exitedPipes[0]);
            $this->awaitZombie($zombiePid);
            $scan = PidNamespaceScan::fromProc(self::HELPER, '/proc');

            // Tracking the shell accounts for its child through the parent PID the reader parsed.
            self::assertNotContains($sleepPid, $scan->untracked([$shellPid]));
            // Untracked, the child shares the shell's standing, which depends on how the test was started.
            $untracked = $scan->untracked([]);
            self::assertSame(in_array($shellPid, $untracked, true), in_array($sleepPid, $untracked, true));
            self::assertNotContains($zombiePid, $untracked);
        } finally {
            if ($sleepPid > 1) {
                self::terminate($sleepPid);
            }
            fclose($shellPipes[1]);
            proc_close($shell);
            proc_close($exited);
        }
    }

    /** @param array<int, array{int, string, list<string>}> $processes Parent PID, state and argument vector by PID. */
    private function scan(array $processes): PidNamespaceScan
    {
        $table = array_map(static fn (array $process): array => ['ppid' => $process[0], 'state' => $process[1], 'argv' => $process[2]], $processes);

        return new PidNamespaceScan(static fn (): array => $table, self::HELPER);
    }

    private static function terminate(int $pid): void
    {
        if (function_exists('posix_kill')) {
            posix_kill($pid, SIGTERM);

            return;
        }
        $process = proc_open(['kill', '-' . SIGTERM, (string) $pid], [], $pipes);
        if (is_resource($process)) {
            proc_close($process);
        }
    }

    private function awaitZombie(int $pid): void
    {
        $deadline = hrtime(true) + 5_000_000_000;
        while (hrtime(true) < $deadline) {
            $stat = (string) @file_get_contents('/proc/' . $pid . '/stat');
            if (str_contains(substr($stat, (int) strrpos($stat, ')')), ') Z ')) {
                return;
            }
            usleep(1000);
        }
        self::fail('The exited child did not become a zombie within five seconds.');
    }

    private function process(int $pid, string $stat, string $commandLine): void
    {
        mkdir($this->proc . '/' . $pid, 0700);
        file_put_contents($this->proc . '/' . $pid . '/stat', $stat . "\n");
        file_put_contents($this->proc . '/' . $pid . '/cmdline', $commandLine);
    }
}
