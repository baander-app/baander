<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\DeploymentJournalLimits;
use App\Shared\Infrastructure\Worker\DeploymentTimeBudget;
use App\Shared\Infrastructure\Worker\LeaseAuthority;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeploymentJournalLimitsTest extends TestCase
{
    /** The operator holds the namespace lock for a whole transaction while control renews its lease. */
    public function testAnOperatorTransactionEndsWhileControlStillRepeatsItsRenewal(): void
    {
        $operator = DeploymentJournalLimits::operator(new DeploymentTimeBudget(DeploymentTimeBudget::OPERATOR_SECONDS));
        self::assertLessThan(LeaseAuthority::CONTROL_RENEW_AHEAD_SECONDS, $operator->transactionMs / 1000);
        self::assertGreaterThan(2 * LeaseAuthority::RETRY_GAP_SECONDS, $operator->pauseMs / 1000, 'A renewal finds the lock free between two attempts.');
    }

    public function testALeaseHelperAnswersBeforeItIsStopped(): void
    {
        foreach ([0.01, 0.5, LeaseAuthority::FIRST_ATTEMPT_SECONDS, 8.0, 20.0] as $seconds) {
            $limits = DeploymentJournalLimits::check($seconds);
            self::assertLessThan(max(0.02, $seconds), $limits->transactionMs / 1000);
            self::assertLessThanOrEqual($limits->transactionMs, $limits->statementMs);
        }
        self::assertGreaterThan(DeploymentJournalLimits::check(2)->statementMs, DeploymentJournalLimits::check(8)->statementMs);
        self::assertLessThan(LeaseAuthority::ACQUISITION_SECONDS, DeploymentJournalLimits::ACQUISITION_SECONDS);
    }

    /** @return iterable<string,array{int,int,int,int}> */
    public static function invalidLimits(): iterable
    {
        yield 'no lock limit' => [1_000, 0, 0, 1];
        yield 'a lock limit above the statement limit' => [1_000, 1_001, 0, 1];
        yield 'a statement limit above a minute' => [60_001, 250, 0, 1];
        yield 'a transaction limit below the statement limit' => [1_000, 250, 999, 1];
        yield 'no attempt' => [1_000, 250, 0, 0];
    }

    #[DataProvider('invalidLimits')]
    public function testRejectsLimitsThatBoundNothing(int $statementMs, int $lockMs, int $transactionMs, int $attempts): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DeploymentJournalLimits($statementMs, $lockMs, $transactionMs, $attempts);
    }
}
