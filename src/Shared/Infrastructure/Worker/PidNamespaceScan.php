<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Finds live processes in a worker unit's PID namespace that no tracked child accounts for. The
 * supervisor is PID 1 there, so the kernel reparents every orphan to it: a direct child of PID 1
 * that is neither tracked nor the supervisor's own helper was left behind by a child that exited,
 * and so is everything beneath it. The supervisor's helpers are the lease helper and any child it
 * has forked that has not yet called exec, which still shows the supervisor's command line. A
 * process entered from outside the namespace, such as a `docker exec`, has parent 0 there and is
 * not the unit's. A zombie has released everything but its PID, so it is not counted.
 */
#[Exclude]
final readonly class PidNamespaceScan
{
    /**
     * @param Closure(): array<int, array{ppid: int, state: string, argv: list<string>}> $processes The namespace's process table by PID.
     * @param string $helperScript Entry point of the lease helper, the supervisor's own transient child.
     */
    public function __construct(private Closure $processes, private string $helperScript)
    {
    }

    public static function fromProc(string $helperScript, string $procDirectory = '/proc'): self
    {
        return new self(static fn (): array => self::read($procDirectory), $helperScript);
    }

    /**
     * @param list<int> $trackedPids Live direct children the supervisor tracks.
     * @return list<int> Live processes outside the tracked children's trees, in ascending order.
     * @throws RuntimeException when the process table cannot be read, which confirms nothing
     */
    public function untracked(array $trackedPids): array
    {
        $table = ($this->processes)();
        $untracked = [];
        foreach ($table as $pid => $process) {
            if ($pid !== 1 && !in_array($process['state'], ['Z', 'X'], true) && !$this->accountedFor($pid, $table, $trackedPids, $table[1]['argv'] ?? null)) {
                $untracked[] = $pid;
            }
        }
        sort($untracked);

        return $untracked;
    }

    /**
     * Walks up from the process to the direct child of PID 1 it descends from.
     *
     * @param array<int, array{ppid: int, state: string, argv: list<string>}> $table
     * @param list<int> $trackedPids
     * @param list<string>|null $supervisorArgv
     */
    private function accountedFor(int $pid, array $table, array $trackedPids, ?array $supervisorArgv): bool
    {
        // A consistent table ends the walk within its size; a longer walk is a cycle from a torn read.
        for ($steps = count($table); $steps > 0; --$steps) {
            if (in_array($pid, $trackedPids, true)) {
                return true;
            }
            $process = $table[$pid] ?? null;
            if ($process === null) {
                // The parent exited while the table was read, so its child is an orphan now.
                return false;
            }
            if ($process['ppid'] === 0) {
                return true;
            }
            if ($process['ppid'] === 1) {
                return in_array($this->helperScript, $process['argv'], true) || ($supervisorArgv !== null && $process['argv'] === $supervisorArgv);
            }
            $pid = $process['ppid'];
        }

        return false;
    }

    /** @return array<int, array{ppid: int, state: string, argv: list<string>}> */
    private static function read(string $procDirectory): array
    {
        $entries = @scandir($procDirectory);
        if ($entries === false) {
            throw new RuntimeException('Cannot list the processes of the worker namespace.');
        }
        $table = [];
        foreach ($entries as $entry) {
            if (preg_match('/\A[1-9][0-9]*\z/D', $entry) !== 1) {
                continue;
            }
            // A process that exits between the listing and these reads leaves nothing to contain.
            $stat = @file_get_contents($procDirectory . '/' . $entry . '/stat');
            $commandLine = @file_get_contents($procDirectory . '/' . $entry . '/cmdline');
            $close = $stat === false ? false : strrpos($stat, ')');
            if ($stat === false || $commandLine === false || $close === false) {
                continue;
            }
            // The command name in parentheses may hold spaces and parentheses; the state and the
            // parent PID are the two fields after its last closing parenthesis.
            $fields = explode(' ', substr($stat, $close + 2));
            if (count($fields) < 2 || preg_match('/\A[0-9]+\z/D', $fields[1]) !== 1) {
                throw new RuntimeException('Unreadable process status in the worker namespace.');
            }
            $table[(int) $entry] = [
                'ppid' => (int) $fields[1],
                'state' => $fields[0],
                'argv' => $commandLine === '' ? [] : explode("\0", rtrim($commandLine, "\0")),
            ];
        }

        return $table;
    }
}
