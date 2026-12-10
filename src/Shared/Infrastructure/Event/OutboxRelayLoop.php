<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Event;

use App\Shared\Infrastructure\Worker\CooperativeLoop;
use Closure;

/**
 * The outbox relay as a cooperative loop. A step relays at most one event and one delivery
 * intent, the smallest pass, so it stays well inside the media loop's 50 ms reaping cadence;
 * under a backlog the step is due again at once, and the host steps the other loops between
 * passes. When neither batch came back full, a failed batch included, the next pass waits a
 * second, as in the single-role outbox relay.
 */
final readonly class OutboxRelayLoop implements CooperativeLoop
{
    public const int BATCH_SIZE = 1;
    public const float INTERVAL_SECONDS = 1.0;

    private Closure $clock;

    /** @param Closure():float|null $clock */
    public function __construct(private OutboxRelayPass $pass, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    public function step(Closure $stopRequested): float
    {
        $full = $this->pass->run(self::BATCH_SIZE)->full;
        $now = ($this->clock)();

        return $full ? $now : $now + self::INTERVAL_SECONDS;
    }
}
