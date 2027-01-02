<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * How long a transaction of the deployment journal may take, and how often it is tried. The
 * defaults are for a single read. The lease checks of a running pair take the limits of check(),
 * and a step that happens once has nothing to follow it and takes those of operator() or
 * acquisition().
 */
#[Exclude]
final readonly class DeploymentJournalLimits
{
    /** From the start of the helper, which is stopped after LeaseAuthority::ACQUISITION_SECONDS, 15 s. */
    public const float ACQUISITION_SECONDS = 13.0;
    /** Of a check's limit, for the start of the helper's PHP and for its answer. */
    private const float CHECK_START_SHARE = 0.25;

    /** @param int $pauseMs between two attempts */
    public function __construct(
        public int $statementMs = 1_000,
        public int $lockMs = 250,
        public int $transactionMs = 0,
        public int $attempts = 1,
        public int $pauseMs = 0,
        private ?DeploymentTimeBudget $budget = null,
    ) {
        if ($lockMs < 1 || $statementMs < $lockMs || $statementMs > 60_000 || ($transactionMs !== 0 && $transactionMs < $statementMs) || $attempts < 1 || $pauseMs < 0) {
            throw new \InvalidArgumentException('The deployment journal requires positive lock and statement limits of at most 60 seconds, a transaction limit no shorter than them and at least one attempt.');
        }
    }

    /**
     * For a command of the operator. The transaction holds the namespace lock, which a renewal of
     * the control unit waits for, so it ends within the time in which control repeats a renewal
     * (LeaseAuthority::CONTROL_RENEW_AHEAD_SECONDS). The pause is longer than the 0.5 s between two
     * renewals and the start of their helper, so that one of them gets the lock before the next attempt.
     */
    public static function operator(DeploymentTimeBudget $budget): self
    {
        return new self(statementMs: 10_000, lockMs: 5_000, transactionMs: 15_000, attempts: 3, pauseMs: 2_000, budget: $budget);
    }

    /**
     * For the one acquisition of a boot. The pooler gives the control role one second in its queue
     * (`query_wait_timeout`), so while PostgreSQL is slow to take connections an attempt fails
     * early and often; the budget ends them, not their number.
     */
    public static function acquisition(?DeploymentTimeBudget $budget = null): self
    {
        return new self(statementMs: 10_000, lockMs: 10_000, transactionMs: 12_000, attempts: PHP_INT_MAX, pauseMs: 500,
            budget: $budget ?? new DeploymentTimeBudget(self::ACQUISITION_SECONDS));
    }

    /**
     * For a renewal or an observation whose helper is stopped after the given seconds. It tries
     * again within them, because a second attempt costs less here than a second helper, and its
     * statements get more time when the helper has more.
     */
    public static function check(float $helperSeconds): self
    {
        $seconds = $helperSeconds * (1 - self::CHECK_START_SHARE);
        $transactionMs = max(4, (int) ($seconds * 1000));
        $half = intdiv($transactionMs, 2);
        $statementMs = min($transactionMs, max(1_000, $half));

        return new self(statementMs: $statementMs, lockMs: intdiv($statementMs, 2), transactionMs: $transactionMs, attempts: PHP_INT_MAX, pauseMs: 100,
            budget: new DeploymentTimeBudget($seconds));
    }

    /**
     * The settings of a transaction that starts now; PostgreSQL reads 0 as no limit.
     *
     * @return array{statement: string, lock: string, transaction: string}
     */
    public function settings(): array
    {
        $transactionMs = $this->budget === null ? $this->transactionMs : (int) ceil($this->budget->grant($this->transactionMs / 1000) * 1000);

        return ['statement' => $this->statementMs . 'ms', 'lock' => $this->lockMs . 'ms', 'transaction' => $transactionMs . 'ms'];
    }

    /** Waits for the pause after the given attempt; false when no other one may follow. */
    public function pauseAfter(int $attempt): bool
    {
        if ($attempt >= $this->attempts) {
            return false;
        }
        usleep($this->pauseMs * 1000);

        return $this->budget?->spent() !== true;
    }
}
