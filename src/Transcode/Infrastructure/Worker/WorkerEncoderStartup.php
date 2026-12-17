<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Shared\Infrastructure\Swoole\Async;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadEncoderQualification;
use App\Transcode\Infrastructure\FFmpeg\HardwareCapabilitiesProber;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use Closure;
use Fiber;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A media worker's encoder start-up: the live encoder snapshot is published at once, and the
 * download encoders join it when their qualification returns, which takes tens of seconds when its
 * cache misses. The qualification runs in a Fiber that the media loop resumes once a step. While it
 * runs, this class is ProcessExecutor's native execution client and suspends the Fiber for as long
 * as one of its commands runs, so the loop admits live work meanwhile. Download work waits until the
 * download encoders are published. While the media loop holds download work for a live start, the
 * qualification's command is stopped with SIGSTOP and the qualification goes no further.
 */
#[Exclude]
final class WorkerEncoderStartup implements NativeExecutionClientInterface
{
    private const array CANCELLED = ['state' => 'exited', 'exitCode' => -1, 'stdout' => '', 'stderr' => '', 'error' => 'The download encoder qualification was cancelled.'];

    /** @var ?Fiber<mixed, mixed, ?QualifiedDownloadEncoders, mixed> null once cancelled */
    private ?Fiber $qualification;

    private ?NativeExecutionHandle $awaited = null;

    private bool $downloadsQualified = false;

    private bool $held = false;

    /**
     * @param Closure(): ?QualifiedDownloadEncoders $qualify
     * @param Closure(?QualifiedDownloadEncoders): void $publish
     */
    private function __construct(
        private readonly NativeExecutionClientInterface $native,
        Closure $qualify,
        private readonly Closure $publish,
    ) {
        $this->qualification = new Fiber($qualify);
    }

    /**
     * Probes the live encoder and starts the download qualification. The live snapshot is published
     * once the qualification first waits for a command; a qualification that does not wait, as on a
     * cached result, publishes it with the download encoders.
     */
    public static function begin(
        HardwareCapabilitiesProber $prober,
        DownloadEncoderQualification $downloads,
        WorkerEncoderCapabilitiesSnapshotStore $snapshots,
        MediaWorkerAuthorityInterface $authority,
        string $workerIdentity,
        NativeExecutionClientInterface $native,
    ): self {
        if (Async::inCoroutine()) {
            throw new \LogicException('The encoder start-up suspends a Fiber, which inside a Swoole coroutine needs its fiber context.');
        }
        $profile = $prober->probeForWorker();
        $bitrateMultiplier = $prober->getBitrateMultiplier();
        $publish = static function (?QualifiedDownloadEncoders $download) use ($authority, $snapshots, $profile, $bitrateMultiplier, $workerIdentity): void {
            $authority->assertActive();
            $snapshots->publish($profile, $bitrateMultiplier, $workerIdentity, $download);
        };
        $startup = new self($native, $downloads->qualify(...), $publish);
        $startup->proceed();
        if (!$startup->downloadsQualified) {
            try {
                $publish(null);
            } catch (\Throwable $error) {
                $startup->cancel();
                throw $error;
            }
        }

        return $startup;
    }

    /** Resumes the download qualification until it next waits for a command. */
    public function advance(): void
    {
        if (!$this->held && $this->qualification?->isSuspended() === true) {
            $this->proceed();
        }
    }

    public function hold(bool $held): void
    {
        if ($held === $this->held) {
            return;
        }
        $this->held = $held;
        if ($this->awaited !== null) {
            $this->native->signal($this->awaited, $held ? 'pause' : 'resume');
        }
    }

    public function downloadsQualified(): bool
    {
        return $this->downloadsQualified;
    }

    /**
     * Stops and releases the command the suspended qualification waits for, so the next generation
     * of media control finds none running, and drops the qualification unpublished and uncached.
     * Dropping a suspended Fiber destroys it: PHP unwinds it through its finally blocks and runs none
     * of its catch blocks, so whatever the qualification catches, it cannot go on to cache a result.
     * The unwinding finally blocks reach this client, which answers them without the daemon, because
     * an exception thrown in a finally block could be caught.
     */
    public function cancel(): void
    {
        if ($this->qualification?->isSuspended() !== true) {
            return;
        }
        try {
            if ($this->awaited !== null) {
                $this->stop($this->awaited);
            }
        } finally {
            $this->awaited = null;
            $this->qualification = null;
        }
    }

    public function handshake(): array
    {
        return $this->native->handshake();
    }

    public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
    {
        return $this->native->submit($argv, $executionTimeoutSeconds, $attempt);
    }

    public function inspect(NativeExecutionHandle $handle): array
    {
        if ($this->qualification === null) {
            return self::CANCELLED;
        }
        $status = $this->native->inspect($handle);
        while (($status['state'] ?? null) === 'running' && Fiber::getCurrent() === $this->qualification) {
            $this->awaited = $handle;
            Fiber::suspend();
            $this->awaited = null;
            $status = $this->native->inspect($handle);
        }

        return $status;
    }

    public function signal(NativeExecutionHandle $handle, string $signal): array
    {
        return $this->qualification === null ? self::CANCELLED : $this->native->signal($handle, $signal);
    }

    public function release(NativeExecutionHandle $handle): bool
    {
        return $this->qualification === null || $this->native->release($handle);
    }

    private function proceed(): void
    {
        $qualification = $this->qualification ?? throw new \LogicException('The download encoder qualification was cancelled.');
        ProcessExecutor::configureNativeExecution($this);
        try {
            if ($qualification->isStarted()) {
                $qualification->resume();
            } else {
                $qualification->start();
            }
        } finally {
            ProcessExecutor::configureNativeExecution($this->native);
        }
        if ($qualification->isTerminated()) {
            ($this->publish)($qualification->getReturn());
            $this->downloadsQualified = true;
        }
    }

    private function stop(NativeExecutionHandle $handle): void
    {
        $this->native->signal($handle, 'stop');
        $deadline = hrtime(true) + 1_000_000_000;
        while (($this->native->inspect($handle)['state'] ?? null) === 'running') {
            if (hrtime(true) >= $deadline) {
                throw new NativeExecutionException('Native media execution did not confirm termination.');
            }
            usleep(50_000);
        }
        if (!$this->native->release($handle)) {
            throw new NativeExecutionException('Native media execution did not confirm release.');
        }
    }
}
