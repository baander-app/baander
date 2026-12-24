<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

/**
 * Logs the failures of a timer that ticks at least once a second, whose every tick fails while
 * a dependency is down. The first failure of each exception class is logged at once, further
 * ones as a single record per interval that counts them, and the recovery once.
 *
 * One instance belongs to one timer in one worker. A tick that handles several items calls
 * succeeded() only when none of them failed; otherwise an item that keeps failing beside
 * working ones would read as a new failure on every tick.
 */
#[Exclude]
final class TickFailureLog
{
    /** @var array<class-string<Throwable>, true> the exception classes logged since the last success */
    private array $seen = [];
    private int $failures = 0;
    private int $unlogged = 0;
    private int $loggedAt = 0;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $failure,
        private readonly string $recovery,
        private readonly float $intervalSeconds = 60.0,
    ) {
    }

    public function failed(Throwable $error): void
    {
        ++$this->failures;
        ++$this->unlogged;
        if (isset($this->seen[$error::class]) && (hrtime(true) - $this->loggedAt) / 1e9 < $this->intervalSeconds) {
            return;
        }

        $this->logger->error($this->failure, ['exception' => $error, 'failures' => $this->unlogged]);
        $this->seen[$error::class] = true;
        $this->unlogged = 0;
        $this->loggedAt = hrtime(true);
    }

    public function succeeded(): void
    {
        if ($this->failures === 0) {
            return;
        }

        $this->logger->notice($this->recovery, ['failures' => $this->failures]);
        $this->seen = [];
        $this->failures = 0;
        $this->unlogged = 0;
    }
}
