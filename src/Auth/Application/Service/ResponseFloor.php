<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Shared\Application\Port\SleeperInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hides how long work for one email address takes: an address with an account and one without
 * cause different work, and both end no sooner than a fixed time after it began.
 */
final readonly class ResponseFloor
{
    public function __construct(
        private ClockInterface $clock,
        private SleeperInterface $sleeper,
        #[Autowire(param: 'auth.response_floor_ms')]
        private int $milliseconds,
    ) {
    }

    /**
     * Runs the work and returns, or throws its exception, once the floor has passed since the
     * start. The wait never exceeds the floor, even if the clock steps back meanwhile.
     *
     * @param \Closure(): void $work
     */
    public function hold(\Closure $work): void
    {
        $startedAt = $this->clock->now();
        try {
            $work();
        } finally {
            $floor = $this->milliseconds / 1000;
            $elapsed = (float) $this->clock->now()->format('U.u') - (float) $startedAt->format('U.u');
            $remaining = $floor - $elapsed;
            if ($remaining > 0) {
                $this->sleeper->sleep(min($remaining, $floor));
            }
        }
    }
}
