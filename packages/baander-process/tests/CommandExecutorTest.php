<?php

declare(strict_types=1);

namespace Baander\Process\Tests;

use Baander\Filesystem\FileLock;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessRunner;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\ProcessWatch;
use PHPUnit\Framework\TestCase;

final class CommandExecutorTest extends TestCase
{
    public function testTimeoutCannotPassWhenTheChildHandlesTerminationAndExitsZero(): void
    {
        foreach ([false, true] as $asynchronous) {
            $executor = new EngineExecutor(ExecutionContext::bounded(5, getenv()));
            $command = new ProcessSpec(
                ['bash', '-c', 'trap "printf cleaned; exit 0" TERM; while true; do sleep 0.02; done'],
                timeout: 0.3,
                processGroup: true,
            );
            try {
                if ($asynchronous) {
                    $executor->wait($executor->start($command), new CompletionPolicy(null));
                } else {
                    $executor->run($command, new CompletionPolicy(null));
                }
                self::fail('Timeout was accepted as a successful command.');
            } catch (CommandFailure $failure) {
                self::assertSame(124, $failure->getCode());
                self::assertNotNull($failure->result);
                self::assertTrue($failure->result->timedOut);
                self::assertSame(0, $failure->result->exitCode);
                self::assertSame('cleaned', $failure->result->stdout);
            } finally {
                $executor->close();
            }
        }
    }

    public function testAWatchMayRunOtherCommandsAndItsErrorsDoNotEndTheWatchedOne(): void
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        $looks = [];
        $watch = new ProcessWatch(static function (float $seconds) use ($executor, &$looks): void {
            $looks[] = [$seconds, $executor->run(new ProcessSpec(['echo', 'seen']))->stdout];
            throw new \RuntimeException('The look failed.');
        }, 0.2);
        try {
            $result = $executor->run(new ProcessSpec(['bash', '-c', 'sleep 3; echo done'], watch: $watch));
        } finally {
            $executor->close();
        }

        self::assertSame([0, "done\n"], [$result->exitCode, $result->stdout]);
        self::assertGreaterThan(1, count($looks));
        self::assertSame(["seen\n"], array_column($looks, 1) |> array_unique(...));
        self::assertGreaterThanOrEqual(0.2, $looks[0][0]);
        self::assertGreaterThan($looks[0][0], $looks[1][0]);
    }

    public function testAnOpenFileReachesTheCommandAtTheGivenDescriptor(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        fwrite($file, 'through the descriptor');
        rewind($file);
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        foreach ([false, true] as $group) {
            $result = $executor->run(new ProcessSpec(['cat', '/dev/fd/9'], processGroup: $group, descriptors: [9 => $file]));
            self::assertSame('through the descriptor', $result->stdout);
        }
        $executor->close();
        $this->expectException(\InvalidArgumentException::class);
        new ProcessSpec(['true'], descriptors: [3 => $file]);
    }

    /** Otherwise a program that outlives its caller would keep the lock for as long as it runs. */
    public function testACommandHoldsTheLockOfItsCallerOnlyWhenItIsGivenTheFile(): void
    {
        $directory = sys_get_temp_dir() . '/baander-command-lock-' . bin2hex(random_bytes(8));
        $path = $directory . '/operation.lock';
        PrivateDirectory::prepare($directory);
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        try {
            foreach ([false, true] as $given) {
                $lock = FileLock::acquire($path);
                $command = $executor->start(new ProcessSpec(['sleep', '30'], descriptors: $given ? [9 => $lock->stream()] : []));
                $lock->release();
                $next = FileLock::tryAcquire($path);
                $executor->stop($command);
                self::assertSame($given, $next === null);
                $next?->release();
            }
        } finally {
            $executor->close();
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    public function testACommandThatEndsBeforeTheFirstIntervalIsNotWatched(): void
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        $looks = 0;
        $watch = new ProcessWatch(static function () use (&$looks): void {
            ++$looks;
        }, 60);
        try {
            self::assertSame(0, $executor->run(new ProcessSpec(['true'], watch: $watch))->exitCode);
        } finally {
            $executor->close();
        }
        self::assertSame(0, $looks);
    }

    /** The commands after the step have as much of the budget as before it. */
    public function testAStepOutsideTheDeadlineRunsToItsEndAndCostsTheOthersNoTime(): void
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(3, getenv()));
        try {
            $result = $executor->outsideDeadline(static fn(): ProcessResult => $executor->run(new ProcessSpec(['sleep', '3.5'])));
            self::assertSame(0, $result->exitCode);
            self::assertSame(0, $executor->run(new ProcessSpec(['true']))->exitCode);
            try {
                $executor->run(new ProcessSpec(['sleep', '30']));
                self::fail('The deadline did not come back.');
            } catch (CommandFailure $failure) {
                self::assertSame(124, $failure->getCode());
            }
        } finally {
            $executor->close();
        }
    }

    public function testTheDeadlineComesBackWhenTheStepOutsideItFails(): void
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        try {
            $executor->outsideDeadline(static fn(): never => throw new \DomainException('The step failed.'));
        } catch (\DomainException) {
        } finally {
            $executor->close();
        }
        self::assertLessThanOrEqual(60, $executor->context->remaining());
        self::assertNotNull($executor->context->deadline);
    }

    public function testGracefulCancellationRetainsTheRequestedInterruptSignal(): void
    {
        $ready = sys_get_temp_dir() . '/baander.app-executor-' . bin2hex(random_bytes(8));
        $executor = new EngineExecutor(ExecutionContext::bounded(5, getenv()));
        try {
            $process = $executor->start(new ProcessSpec(
                ['bash', '-c', 'trap "exit 0" INT; touch "$1"; while true; do sleep 0.02; done', 'fixture', $ready],
                processGroup: true,
            ));
            while (!is_file($ready)) {
                $executor->checkpoint();
                $executor->pump();
                usleep(5_000);
            }
            $process->cancel(2);
            try {
                $executor->wait($process, new CompletionPolicy(null));
                self::fail('Cancellation was accepted.');
            } catch (CommandFailure $failure) {
                self::assertSame(130, $failure->getCode());
                self::assertNotNull($failure->result);
                self::assertSame(0, $failure->result->exitCode);
                self::assertSame(2, $failure->result->requestedSignal);
            }
        } finally {
            $executor->close();
            if (is_file($ready)) {
                unlink($ready);
            }
        }
    }

    public function testExpectedNonzeroExitAndExplicitStopHaveDistinctOutcomes(): void
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(5, getenv()));
        try {
            $command = new ProcessSpec(['bash', '-c', 'printf diagnostic >&2; exit 7']);
            self::assertSame(7, $executor->run($command, new CompletionPolicy([7]))->exitCode);
            try {
                $executor->run($command);
                self::fail('Unexpected nonzero exit was accepted.');
            } catch (CommandFailure $failure) {
                self::assertSame(7, $failure->getCode());
                self::assertStringContainsString('diagnostic', $failure->getMessage());
            }
            $process = $executor->start(new ProcessSpec(['bash', '-c', 'sleep 10'], processGroup: true));
            $observed = $executor->stop($process);
            self::assertTrue($observed->cancelled);
            self::assertSame(15, $observed->requestedSignal);
        } finally {
            $executor->close();
        }
    }

    public function testCommandEnvironmentIsScopedAndCanExplicitlyReplaceTheSnapshot(): void
    {
        $before = getenv();
        $executor = new EngineExecutor(new ExecutionContext(['BAANDER_EXECUTOR_VALUE' => 'base']));
        try {
            $command = [PHP_BINARY, '-r', 'echo getenv("BAANDER_EXECUTOR_VALUE") ?: "absent";'];
            self::assertSame('overlay', $executor->run(new ProcessSpec($command, environment: ['BAANDER_EXECUTOR_VALUE' => 'overlay']))->stdout);
            self::assertSame('base', $executor->run(new ProcessSpec($command))->stdout);
            self::assertSame('absent', $executor->run(new ProcessSpec($command, replaceEnvironment: true))->stdout);
            self::assertSame($before, getenv());
        } finally {
            $executor->close();
        }
    }

    /** As on a host under load. An executable that is missing says so at once all the same. */
    public function testAProcessGroupThatComesUpSlowlyIsNotGivenUp(): void
    {
        $root = sys_get_temp_dir() . '/baander-slow-group-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        file_put_contents($root . '/setsid', "#!/bin/sh\n[ -e " . $root . "/broken ] && exit 1\nsleep 1.5\nPATH=\${PATH#*:} exec setsid \"$@\"\n");
        chmod($root . '/setsid', 0700);
        $executor = new EngineExecutor(ExecutionContext::bounded(30, [...getenv(), 'PATH' => $root . ':' . getenv('PATH')]));
        try {
            self::assertSame('ran', $executor->run(new ProcessSpec(['printf', 'ran'], processGroup: true))->stdout);
            touch($root . '/broken');
            $began = microtime(true);
            try {
                $executor->run(new ProcessSpec(['printf', 'ran'], processGroup: true));
                self::fail('A group without a launcher was taken.');
            } catch (\RuntimeException $error) {
                self::assertSame('Process-group launcher did not establish an owned session.', $error->getMessage());
                self::assertLessThan(1.4, microtime(true) - $began);
            }
        } finally {
            $executor->close();
            array_map(unlink(...), glob($root . '/*') ?: []);
            rmdir($root);
        }
    }

    public function testCompletedHandlesAndTheirCapturedOutputAreReleased(): void
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(10, getenv()));
        try {
            for ($index = 0; $index < 6; $index++) {
                $process = $executor->start(new ProcessSpec([PHP_BINARY, '-r', 'echo str_repeat("a", 1048576);']));
                $reference = \WeakReference::create($process);
                self::assertSame(1_048_576, strlen($executor->wait($process)->stdout));
                unset($process);
                self::assertNull($reference->get(), 'Completed output is retained by the executor.');
            }
        } finally {
            $executor->close();
        }
    }

    public function testCleanupGetsItsOwnFiniteBudgetAfterTheOrdinaryDeadline(): void
    {
        $ordinary = new EngineExecutor(new ExecutionContext(getenv(), deadline: hrtime(true) / 1_000_000_000 - 1));
        try {
            $ordinary->run(new ProcessSpec(['bash', '-c', 'exit 0']));
            self::fail('Expired context spawned a successful command.');
        } catch (CommandFailure $failure) {
            self::assertSame(124, $failure->getCode());
        } finally {
            $ordinary->close();
        }
        $cleanup = new EngineExecutor(ExecutionContext::bounded(2, getenv(), ignoreCancellation: true));
        try {
            self::assertSame('removed', $cleanup->run(new ProcessSpec(['bash', '-c', 'printf removed']))->stdout);
        } finally {
            $cleanup->close();
        }
    }

    public function testAsynchronousFailureKeepsItsLogReferenceAfterPumping(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-executor-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $log = $directory . '/command.log';
        $executor = new EngineExecutor(ExecutionContext::bounded(5, getenv()));
        try {
            $process = $executor->start(new ProcessSpec(['bash', '-c', 'printf diagnostic >&2; exit 9'], logPath: $log));
            while ($process->result() === null) {
                $executor->checkpoint();
                $executor->pump();
            }
            try {
                $executor->wait($process);
                self::fail('Failure was accepted.');
            } catch (CommandFailure $failure) {
                self::assertSame(9, $failure->getCode());
                self::assertStringContainsString($log, $failure->getMessage());
            }
        } finally {
            $executor->close();
            if (is_file($log)) {
                unlink($log);
            }
            rmdir($directory);
        }
    }

    public function testRetainedFailureDoesNotCrashTheProcessDuringShutdown(): void
    {
        $source = <<<'PHP'
            require $argv[1];
            $GLOBALS['executor'] = new Baander\Process\Execution\EngineExecutor(new Baander\Process\Execution\ExecutionContext(getenv()));
            try {
                $GLOBALS['executor']->run(new Baander\Process\Execution\ProcessSpec(['bash', '-c', 'sleep 2'], timeout: 0.05, processGroup: true));
            } catch (Baander\Process\Execution\CommandFailure $failure) {
                echo $failure->getCode(), "\n";
            }
            PHP;
        $result = new ProcessRunner()->run(new ProcessSpec(
            [PHP_BINARY, '-r', $source, dirname(__DIR__, 3) . '/scripts/bootstrap.php'],
            environment: getenv(),
            timeout: 5,
        ));
        self::assertSame("124\n", $result->stdout);
        self::assertSame(0, $result->exitCode, $result->stderr);
    }
}
