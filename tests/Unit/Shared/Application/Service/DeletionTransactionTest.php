<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\Service;

use App\Shared\Application\DTO\DeletionLimits;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\QueryTimeFault;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\DeletionLockInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\DeletionTransaction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class DeletionTransactionTest extends TestCase
{
    /** @var list<string> */
    private array $log = [];
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2027-01-01 20:00:00');
    }

    /** @param list<string> $before */
    #[TestWith(['beforeTitles', ['share, 250 ms for a lock, 500 ms for a statement']])]
    #[TestWith(['ofAccount', ['hold, 250 ms for a lock, 5000 ms for a statement']])]
    public function testTheLockAndTheLimitsComeFirst(string $kind, array $before): void
    {
        $result = $this->deletions()->{$kind}(fn (): string => $this->logs('delete'));

        self::assertSame('delete', $result);
        self::assertSame(['begin', ...$before, 'delete', 'commit'], $this->log);
    }

    /** @param list<string> $before */
    #[TestWith(['ofTitles', []])]
    #[TestWith(['ofSomeTitles', ['commit before the disk']])]
    public function testADeletionOfTitlesLocksAllOfThemFirst(string $kind, array $before): void
    {
        $result = $this->deletions()->{$kind}(function (): \Closure {
            $this->logs('lock');

            return fn (): string => $this->logs('delete');
        });

        self::assertSame('delete', $result);
        self::assertSame(['begin', 'share, 25 ms for a lock, 500 ms for a statement', ...$before, 'lock', '1000 ms', 'delete', 'commit'], $this->log);
    }

    public function testNothingIsDeletedWhenNothingIsLeft(): void
    {
        $left = [fn (): string => $this->logs('delete')];
        $lock = static function () use (&$left): ?\Closure {
            return array_shift($left);
        };

        $results = array_map(fn (): ?string => $this->deletions()->ofTitles($lock), range(1, 2));

        self::assertSame(['delete', null], $results);
        $share = 'share, 25 ms for a lock, 500 ms for a statement';
        self::assertSame(['begin', $share, '1000 ms', 'delete', 'commit', 'begin', $share, 'commit'], $this->log);
    }

    /** A slow database needs more time for the same rows, but a wait for others must not become longer. */
    public function testOnlyWhatDeletesGetsTwiceTheTime(): void
    {
        $attempts = 0;
        $tooLong = static fn (): mixed => throw new class('statement timeout') extends \RuntimeException implements QueryTimeFault {};

        $this->deletions()->ofTitles(static function () use (&$attempts, $tooLong): \Closure {
            return match (++$attempts) {
                1, 3 => $tooLong(),
                2, 4 => $tooLong,
                default => static fn (): null => null,
            };
        });

        $limits = array_filter($this->log, static fn (string $entry): bool => preg_match('/^\d+ ms$/', $entry) === 1) |> array_values(...);
        self::assertSame(['1000 ms', '2000 ms', '4000 ms'], $limits);
        self::assertCount(5, array_keys($this->log, 'share, 25 ms for a lock, 500 ms for a statement', true));
    }

    /** More often than a fixed small number of attempts would allow. */
    public function testItGivesWayToAnotherTransactionAndRunsAgainAfterAPause(): void
    {
        $attempts = 0;

        $this->deletions()->beforeTitles(static function () use (&$attempts): void {
            if (++$attempts < 20) {
                throw $attempts % 2 === 0 ? self::deadlock() : self::lockWait();
            }
        });

        $share = 'share, 250 ms for a lock, 500 ms for a statement';
        $attempt = ['begin', $share, 'rollback', 'pause'];
        self::assertSame([...array_merge(...array_fill(0, 19, $attempt)), 'begin', $share, 'commit'], $this->log);
    }

    public function testItGivesUpAfterAMinute(): void
    {
        $begun = $this->clock->now();
        $failure = self::lockWait();

        $thrown = null;
        try {
            $this->deletions()->ofAccount(static fn (): mixed => throw $failure);
        } catch (LockWaitFault $thrown) {
        }

        self::assertSame($failure, $thrown);
        self::assertEqualsWithDelta(60, (float) $this->clock->now()->format('U.u') - (float) $begun->format('U.u'), 0.2);
    }

    public function testAnotherFailureIsNotRepeated(): void
    {
        $failure = new \RuntimeException('refused');

        $thrown = null;
        try {
            $this->deletions()->beforeTitles(static fn (): mixed => throw $failure);
        } catch (\RuntimeException $thrown) {
        }

        self::assertSame([$failure, 1], [$thrown, count(array_keys($this->log, 'begin', true))]);
    }

    private function deletions(): DeletionTransaction
    {
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->log[] = 'begin';
            $end = 'rollback';
            try {
                $result = $operation();
                $end = 'commit';

                return $result;
            } finally {
                $this->log[] = $end;
            }
        });
        $lock = $this->createStub(DeletionLockInterface::class);
        foreach (['shareForTitles' => 'share', 'holdForAccount' => 'hold'] as $method => $entry) {
            $lock->method($method)->willReturnCallback(function (DeletionLimits $limits) use ($entry): void {
                self::assertLessThan(1000, max($limits->turn, $limits->lock), 'PostgreSQL looks for a deadlock after a second.');
                $this->log[] = sprintf('%s, %d ms for a lock, %d ms for a statement', $entry, $limits->lock, $limits->statement);
            });
        }
        $lock->method('commitBeforeTheDisk')->willReturnCallback(function (): void {
            $this->log[] = 'commit before the disk';
        });
        $lock->method('limitStatements')->willReturnCallback(fn (int $milliseconds): string => $this->logs($milliseconds . ' ms'));
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(function (float $seconds): void {
            $this->clock->sleep($seconds);
            $this->log[] = 'pause';
        });

        return new DeletionTransaction($transaction, $lock, $sleeper, $this->clock);
    }

    private function logs(string $entry): string
    {
        return $this->log[] = $entry;
    }

    private static function deadlock(): TransactionDeadlockException
    {
        return new TransactionDeadlockException(new \RuntimeException('deadlock detected'));
    }

    private static function lockWait(): LockWaitFault&\RuntimeException
    {
        return new class('lock timeout') extends \RuntimeException implements LockWaitFault {};
    }
}
