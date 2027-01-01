<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use App\Shared\Application\Port\SleeperInterface;
use Psr\Clock\ClockInterface;

/**
 * Runs the transactions of a large deletion one after the other. How much each of them deletes follows from the time
 * that the one before it took, because PostgreSQL I/O does not yield and a web worker answers nobody else meanwhile.
 */
final readonly class DeletionInParts
{
    private const float PART_SECONDS = 0.02;
    private const int SMALLEST_PART = 10;
    private const int LARGEST_PART = 500;
    private const float SHORTEST_PAUSE_SECONDS = 0.005;
    /** A part that took longer waited for a lock, or the database is slow. */
    private const float LONGEST_PAUSE_SECONDS = 0.1;

    public function __construct(
        private SleeperInterface $sleeper,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Pauses for as long as a part took. That leaves the database half of the time to others, and the projector of
     * the live updates keeps up with what the parts tell it.
     *
     * @param \Closure(int): bool $deleteSome runs one transaction, given how many rows it deletes at most, and answers
     *                                        false when nothing was left
     */
    public function run(\Closure $deleteSome): void
    {
        $most = self::SMALLEST_PART;
        do {
            $begun = $this->clock->now();
            $deleted = $deleteSome($most);
            $seconds = (float) $this->clock->now()->format('U.u') - (float) $begun->format('U.u');
            $pause = min($seconds, self::LONGEST_PAUSE_SECONDS);
            $this->sleeper->sleep(max($pause, self::SHORTEST_PAUSE_SECONDS));
            $most = match (true) {
                $seconds > self::PART_SECONDS => max(self::SMALLEST_PART, intdiv($most, 2)),
                $seconds < self::PART_SECONDS / 2 => min(self::LARGEST_PART, $most * 2),
                default => $most,
            };
        } while ($deleted);
    }
}
