<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\TitleHoldersLockInterface;
use App\Shared\Application\Port\TitleRowsLockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The locks that a deletion of titles takes around their rows, in the contexts that keep members' rows of them.
 * Its whole order is: the lock that account departures take (DeletionLockInterface), what holds the titles, the
 * titles in ID order, and the members' rows below them.
 */
final readonly class TitleDeletionLocks
{
    /**
     * @param iterable<TitleHoldersLockInterface> $holders
     * @param iterable<TitleRowsLockInterface>    $rows
     */
    public function __construct(
        #[AutowireIterator(TitleHoldersLockInterface::class)]
        private iterable $holders,
        #[AutowireIterator(TitleRowsLockInterface::class)]
        private iterable $rows,
    ) {
    }

    /** Before the transaction locks the titles. */
    public function lockHolders(DeletedTitles $titles): void
    {
        foreach ($this->holders as $holders) {
            $holders->lockHolders($titles);
        }
    }

    /** Once the transaction holds the titles FOR UPDATE. */
    public function lockRows(DeletedTitles $titles): void
    {
        foreach ($this->rows as $rows) {
            $rows->lockRows($titles);
        }
    }
}
