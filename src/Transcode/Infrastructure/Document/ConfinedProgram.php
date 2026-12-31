<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Document;

use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Storage\WorkerOwnedTree;
use RuntimeException;

/**
 * Runs a program on an untrusted document under the disc runtime's `confine` mode: it reads that file and
 * writes to one scratch folder.
 *
 * @phpstan-type ProgramResult array{code: int, output: string, error: string}
 */
final class ConfinedProgram
{
    /** The launcher limits the size of each file and not their number. */
    public const int SCRATCH_BYTES = 256 * 1024 ** 2;

    private const int KILLED = 128 + SIGKILL;

    /**
     * How a run past a limit ends: a stop for its scratch folder or too much output on the local path, a
     * file over the launcher's size limit, or a kill for the time, the output on the native daemon's path
     * or the host's memory.
     */
    private const array LIMIT_EXITS = [-1, 128 + SIGXFSZ, self::KILLED];

    private const array CRASHES = [128 + SIGSEGV, 128 + SIGABRT, 128 + SIGBUS, 128 + SIGFPE, 128 + SIGILL, 128 + SIGSYS];

    private const string LAUNCH_FAILURE = 'Confined media command failed: ';

    /**
     * Stops the program when `$continue` says so or its scratch folder passes the limit.
     *
     * @param non-empty-list<string> $command
     * @param null|callable(): bool $continue
     * @param bool $asDocument for a program that also reads discs, which holds it to the rules of the others
     *
     * @return ProgramResult
     */
    public static function run(string $path, string $scratch, array $command, int $seconds, ?callable $continue = null, bool $asDocument = false): array
    {
        return self::follow([
            NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', ...($asDocument ? [NativeMediaCommand::DOCUMENT_MODE] : []),
            '--read', $path, '--write', $scratch, '--', ...$command,
        ], $scratch, $seconds, $continue);
    }

    /**
     * Runs the reader of books on what was unpacked of one in the scratch folder.
     *
     * @param null|callable(): bool $continue as for run()
     *
     * @return ProgramResult
     */
    public static function readBook(string $task, string $scratch, int $seconds, ?callable $continue = null): array
    {
        return self::follow(NativeMediaCommand::bookReader($task, $scratch), $scratch, $seconds, $continue);
    }

    /**
     * @param non-empty-list<string> $command
     * @param null|callable(): bool $continue
     *
     * @return ProgramResult
     */
    private static function follow(array $command, string $scratch, int $seconds, ?callable $continue): array
    {
        $follow = static fn(): bool => WorkerOwnedTree::bytes($scratch, self::SCRATCH_BYTES) <= self::SCRATCH_BYTES
            && ($continue === null || $continue());
        try {
            return ProcessExecutor::exec($command, $seconds, $follow);
        } catch (LocalProcessTimeoutException $timeout) {
            return ['code' => self::KILLED, 'output' => '', 'error' => $timeout->getMessage()];
        }
    }

    /**
     * What a result says whichever program ran: the server cannot confine it, a limit ended it, or it came to an
     * end. Null leaves the exit code and the messages to the caller, who knows the program.
     *
     * @param ProgramResult $result
     *
     * @throws RuntimeException when the program could not run or its folder took no more
     */
    public static function outcome(array $result): ?DocumentOutcome
    {
        $error = $result['error'];

        return match (true) {
            preg_match('/^' . self::LAUNCH_FAILURE . '.*(?:Landlock|syscall filter)/', $error) === 1 => DocumentOutcome::ConfinementUnavailable,
            str_starts_with($error, self::LAUNCH_FAILURE),
            str_contains($error, 'Output file write error') => throw new RuntimeException('A program for documents could not run: ' . trim($error)),
            in_array($result['code'], self::LIMIT_EXITS, true) => DocumentOutcome::LimitReached,
            default => null,
        };
    }

    /** Whether the document brought the program down. */
    public static function isCrash(int $code): bool
    {
        return in_array($code, self::CRASHES, true);
    }

    /**
     * @template T
     *
     * @param callable(string): T $work
     *
     * @return T
     */
    public static function inScratch(string $prefix, callable $work): mixed
    {
        $scratch = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8));
        if (!mkdir($scratch, 0700)) {
            throw new RuntimeException('The scratch folder of a program for documents could not be created.');
        }
        try {
            return $work($scratch);
        } finally {
            WorkerOwnedTree::remove($scratch);
        }
    }
}
