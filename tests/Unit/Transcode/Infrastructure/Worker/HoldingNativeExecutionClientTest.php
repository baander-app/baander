<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Port\DownloadYieldReason;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Infrastructure\Worker\HoldingNativeExecutionClient;
use PHPUnit\Framework\TestCase;

/** The daemon client here records each request; the slot holds while the test says so. */
final class HoldingNativeExecutionClientTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];
    private bool $held = false;
    private HoldingNativeExecutionClient $client;

    protected function setUp(): void
    {
        $record = function (string $request): void {
            $this->requests[] = $request;
        };
        $daemon = new class ($record) implements NativeExecutionClientInterface {
            private int $attempts = 0;

            /** @param \Closure(string): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function handshake(): array
            {
                return ['ready' => true];
            }

            public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
            {
                ($this->record)('submit');

                return new NativeExecutionHandle(str_repeat((string) ++$this->attempts, 64), $this->attempts);
            }

            public function inspect(NativeExecutionHandle $handle): array
            {
                ($this->record)('inspect');

                return ['state' => 'running'];
            }

            public function signal(NativeExecutionHandle $handle, string $signal): array
            {
                ($this->record)($signal . ' ' . $handle->attempt);

                return ['state' => 'running'];
            }

            public function release(NativeExecutionHandle $handle): bool
            {
                ($this->record)('release');

                return true;
            }
        };
        $slot = new class (fn (): bool => $this->held) implements DownloadSlotInterface {
            /** @param \Closure(): bool $held */
            public function __construct(private readonly \Closure $held)
            {
            }

            public function yieldReason(): ?DownloadYieldReason
            {
                return null;
            }

            public function held(): bool
            {
                return ($this->held)();
            }
        };
        $this->client = new HoldingNativeExecutionClient($daemon, $slot);
    }

    public function testAHeldCommandIsStoppedOnceAndContinuedOnceTheHoldEnds(): void
    {
        $handle = $this->client->submit(['ffmpeg']);
        $this->held = true;
        $this->client->inspect($handle);
        $this->client->inspect($handle);
        $this->held = false;
        $this->client->inspect($handle);

        self::assertSame(['submit', 'pause 1', 'inspect', 'inspect', 'resume 1', 'inspect'], $this->requests);
    }

    public function testACommandSubmittedDuringAHoldIsStoppedAtOnce(): void
    {
        $this->held = true;

        $this->client->submit(['ffmpeg']);

        self::assertSame(['submit', 'pause 1'], $this->requests);
    }

    public function testACommandTheChildEndsIsLeftToItsKillAndAReleasedOneIsForgotten(): void
    {
        $this->held = true;
        $ended = $this->client->submit(['ffmpeg']);
        $this->client->signal($ended, 'stop');
        $this->held = false;
        $this->client->inspect($ended);
        $this->client->release($ended);
        $this->client->inspect($ended);

        self::assertSame(['submit', 'pause 1', 'stop 1', 'inspect', 'release', 'inspect'], $this->requests, 'No resume follows the stop.');
    }
}
