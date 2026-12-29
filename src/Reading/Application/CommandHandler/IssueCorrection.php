<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;

/** Runs an administrator's change of an issue while no import and no other correction writes in its library. */
final readonly class IssueCorrection
{
    public function __construct(
        private PublicationRepositoryInterface $publications,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(Issue): T $correct
     *
     * @return T
     *
     * @throws ReadingNotFoundException
     */
    public function of(PublicId $issue, callable $correct): mixed
    {
        $found = $this->publications->findIssueByPublicId($issue) ?? throw ReadingNotFoundException::issue($issue);

        return $this->transaction->run(function () use ($issue, $found, $correct): mixed {
            $this->publications->lockLibrary($found->getLibraryId());
            // Read again: whatever held the lock may have changed the issue or joined it to another.
            $locked = $this->publications->findIssue($found->getId()) ?? throw ReadingNotFoundException::issue($issue);

            return $correct($locked);
        });
    }
}
