<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\StopSignals;
use App\Tests\Unit\Transcode\Infrastructure\Worker\InMemoryMediaSlotRecord;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Infrastructure\Worker\MediaWorkerAuthorityInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
final class StopSignalsTest extends TestCase
{
    private bool $async;

    /** @var array<int, callable|int> */
    private array $handlers = [];

    /** @var list<int> signals the previous handlers below received */
    private array $previousReceived = [];

    protected function setUp(): void
    {
        $this->async = pcntl_async_signals();
        foreach ([SIGTERM, SIGINT] as $signal) {
            $this->handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $received): void {
                $this->previousReceived[] = $received;
            });
        }
        pcntl_async_signals(false);
    }

    protected function tearDown(): void
    {
        foreach ($this->handlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        pcntl_async_signals($this->async);
    }

    /** @return iterable<string, array{int}> */
    public static function stopSignals(): iterable
    {
        yield 'SIGTERM' => [SIGTERM];
        yield 'SIGINT' => [SIGINT];
    }

    #[DataProvider('stopSignals')]
    public function testAStopSignalDuringTheBodySetsTheStopFlagThroughAnAsynchronousHandler(int $signal): void
    {
        $observed = StopSignals::observe(function (Closure $stopRequested) use ($signal): array {
            $before = $stopRequested();
            self::assertTrue(pcntl_async_signals(), 'Signals are handled asynchronously while the body runs.');
            self::signalSelf($signal);

            return [$before, self::awaitStop($stopRequested)];
        });

        self::assertSame([false, true], $observed);
        self::assertSame([], $this->previousReceived, 'The stop handler replaced the previous one while the body ran.');
    }

    public function testThePreviousHandlersAndAsynchronousModeReturnAfterTheBody(): void
    {
        StopSignals::observe(static fn (Closure $stopRequested): bool => $stopRequested());

        $this->assertPreviousDispositionRestored();
    }

    public function testThePreviousHandlersAndAsynchronousModeReturnWhenTheBodyThrows(): void
    {
        $error = new \RuntimeException('Worker loop failed.');
        $thrown = null;
        try {
            StopSignals::observe(static function () use ($error): never {
                throw $error;
            });
        } catch (\RuntimeException $actual) {
            $thrown = $actual;
        }

        self::assertSame($error, $thrown, 'The body\'s error reaches the caller.');

        $this->assertPreviousDispositionRestored();
    }

    public function testTheMediaRunnerStopsOnASignalAfterReadinessAndRestoresThePreviousDisposition(): void
    {
        $ready = 0;
        $media = new MediaWorkerRunner(
            $this->createStub(TranscodeExecutionOwnershipPort::class),
            $this->createStub(AudioRenditionRuntimePort::class),
            $this->createStub(DiscMenuSessionStoreInterface::class), $this->createStub(DownloadWorkSourceInterface::class),
            $this->createStub(PagePictureBatchesInterface::class),
            $this->createStub(MediaWorkerAuthorityInterface::class),
            new InMemoryMediaSlotRecord(),
            new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: 1),
        );

        $media->runUntilSignalled(static function () use (&$ready): void {
            ++$ready;
            self::signalSelf(SIGTERM);
        });

        self::assertSame(1, $ready);
        self::assertFalse($media->holdsDescendants());
        $this->assertPreviousDispositionRestored();
    }

    private function assertPreviousDispositionRestored(): void
    {
        self::assertFalse(pcntl_async_signals());
        // Synchronous mode delivers a pending signal at the next dispatch, to the previous handler.
        self::signalSelf(SIGTERM);
        self::signalSelf(SIGINT);
        pcntl_signal_dispatch();
        self::assertSame([SIGTERM, SIGINT], $this->previousReceived);
    }

    /**
     * The asynchronous handler runs at the interpreter's next safe point after delivery.
     *
     * @param Closure():bool $stopRequested
     */
    private static function awaitStop(Closure $stopRequested): bool
    {
        $deadline = hrtime(true) + 1_000_000_000;
        while (!$stopRequested() && hrtime(true) < $deadline) {
            usleep(1000);
        }

        return $stopRequested();
    }

    private static function signalSelf(int $signal): void
    {
        if (function_exists('posix_kill')) {
            self::assertTrue(posix_kill(getmypid(), $signal));

            return;
        }
        $process = proc_open(['kill', '-' . $signal, (string) getmypid()], [], $pipes);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
    }
}
