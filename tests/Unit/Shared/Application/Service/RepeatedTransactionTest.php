<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\Service;

use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Service\RepeatedTransaction;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use PHPUnit\Framework\TestCase;

final class RepeatedTransactionTest extends TestCase
{
    private PassThroughTransaction $transaction;

    protected function setUp(): void
    {
        $this->transaction = new PassThroughTransaction();
    }

    public function testADeadlockRunsTheOperationInANewTransaction(): void
    {
        $result = RepeatedTransaction::run($this->transaction, fn (): string => $this->transaction->runs < 3 ? throw self::deadlock() : 'written');

        self::assertSame(['written', 3], [$result, $this->transaction->runs]);
    }

    public function testTheThirdDeadlockIsTheCallers(): void
    {
        $this->assertGivesUp(self::deadlock(), afterRuns: 3);
    }

    public function testAnotherFailureIsNotRepeated(): void
    {
        $this->assertGivesUp(new \RuntimeException('refused'), afterRuns: 1);
    }

    private function assertGivesUp(\RuntimeException $failure, int $afterRuns): void
    {
        $thrown = null;
        try {
            RepeatedTransaction::run($this->transaction, fn (): string => $this->transaction->runs < 9 ? throw $failure : 'repeated without end');
        } catch (\RuntimeException $thrown) {
        }

        self::assertSame([$failure, $afterRuns], [$thrown, $this->transaction->runs]);
    }

    private static function deadlock(): TransactionDeadlockException
    {
        return new TransactionDeadlockException(new \RuntimeException('deadlock detected'));
    }
}
