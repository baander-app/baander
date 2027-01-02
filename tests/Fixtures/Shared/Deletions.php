<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use App\Shared\Application\DTO\DeletionLimits;
use App\Shared\Application\Port\DeletionLockInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Infrastructure\Doctrine\DeletionLock;
use App\Tests\Fixtures\Library\PatientDeletionLock;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/** The transaction of a deletion for a handler that a test puts together itself. */
final class Deletions
{
    /**
     * For a race, in which a wrong order of locks has to end in a deadlock.
     *
     * @param Connection $connection the session of the transaction
     */
    public static function in(TransactionPortInterface $transaction, Connection $connection): DeletionTransaction
    {
        return self::with($transaction, new PatientDeletionLock(new DeletionLock($connection)), new NativeClock());
    }

    public static function inParts(): DeletionInParts
    {
        return new DeletionInParts(self::sleeper(new NativeClock()), new NativeClock());
    }

    /** Without a database, so there is nothing to lock, and a pause takes no time. */
    public static function withoutLock(TransactionPortInterface $transaction): DeletionTransaction
    {
        return self::with($transaction, new class implements DeletionLockInterface {
            public function shareForTitles(DeletionLimits $limits): void
            {
            }

            public function holdForAccount(DeletionLimits $limits): void
            {
            }

            public function limitStatements(int $milliseconds): void
            {
            }

            public function commitBeforeTheDisk(): void
            {
            }
        }, new MockClock());
    }

    private static function with(TransactionPortInterface $transaction, DeletionLockInterface $lock, ClockInterface $clock): DeletionTransaction
    {
        return new DeletionTransaction($transaction, $lock, self::sleeper($clock), $clock);
    }

    private static function sleeper(ClockInterface $clock): SleeperInterface
    {
        return new readonly class ($clock) implements SleeperInterface {
            public function __construct(private ClockInterface $clock)
            {
            }

            public function sleep(float $seconds): void
            {
                $this->clock->sleep($seconds);
            }
        };
    }
}
