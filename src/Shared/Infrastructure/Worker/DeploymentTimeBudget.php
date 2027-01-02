<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The time that all Docker calls and journal transactions of one command share. Whoever started
 * the command kills it at a deadline of its own and never learns the outcome, so the command has
 * to end first: each step gets its own limit or what is left, and none starts after the end.
 *
 * For the operator that deadline is Baander\Deployment\Workers\Lifecycle::OPERATOR_SECONDS, 240 s.
 * They hold OPERATOR_SECONDS and CLOSING_SECONDS, each with CONNECT_SECONDS for a connection that
 * began before its end, and the start of the container. COMMIT has no limit, so this is what the
 * command allows for and no proof.
 */
#[Exclude]
final readonly class DeploymentTimeBudget
{
    public const float OPERATOR_SECONDS = 140.0;
    /** For the retirement request of a command that failed, which needs time after the work's has run out. */
    public const float CLOSING_SECONDS = 15.0;
    /**
     * What PostgreSQL's limits do not see: 10 s for a database host that does not answer
     * (`tcp_user_timeout`), and the pooler's queue (`query_wait_timeout`, 10 s) twice, for the
     * statement that sets the session's time zone and for BEGIN.
     */
    public const float CONNECT_SECONDS = 30.0;

    private float $deadline;

    /** @param (Closure(): float)|null $clock the host's monotonic clock */
    public function __construct(float $seconds, private ?Closure $clock = null)
    {
        $this->deadline = $this->now() + $seconds;
    }

    /** The given limit, or what is left of the budget when that is less. */
    public function grant(float $seconds): float
    {
        $left = $this->deadline - $this->now();
        if ($left <= 0) {
            throw new \RuntimeException('The command has used its time; no further step was started.');
        }

        return min($seconds, $left);
    }

    public function spent(): bool
    {
        return $this->deadline <= $this->now();
    }

    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }
}
