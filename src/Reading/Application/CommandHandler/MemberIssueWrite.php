<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Runs a member's write about an issue in one transaction that locks the account and then the issue. */
final readonly class MemberIssueWrite
{
    public function __construct(
        private ReadingPositionStoreInterface $positions,
        private PageMarkStoreInterface $marks,
        private IssueCopyResolverInterface $copies,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(Uuid, ResolvedIssueCopy): T $write takes the issue's ID and the copy that gives it its pages
     *
     * @return T
     *
     * @throws NotFoundException when the account is gone or the member cannot open the issue
     */
    public function of(Uuid $member, PublicId $issue, LibraryReadScope $scope, callable $write): mixed
    {
        return $this->transaction->run(function () use ($member, $issue, $scope, $write): mixed {
            $this->holdMember($member);
            $id = $this->positions->holdIssue($issue, $scope);
            $copy = $this->copies->best($issue, $scope);
            if ($id === null || $copy === null) {
                throw ReadingNotFoundException::issue($issue);
            }

            return $write($id, $copy);
        });
    }

    /**
     * The same for a mark, whose issue is held. A join that this waited for moved the mark on and removed
     * the issue, so the mark says again where it is.
     *
     * @template T
     *
     * @param callable(): T $write
     *
     * @return T|null null without a write when the member has no such mark
     *
     * @throws NotFoundException when the account is gone or the member cannot open the issue of the mark
     */
    public function ofMark(Uuid $member, PublicId $mark, LibraryReadScope $scope, callable $write): mixed
    {
        return $this->transaction->run(function () use ($member, $mark, $scope, $write): mixed {
            $this->holdMember($member);
            $issue = $this->marks->issueOf($member, $mark);
            while ($issue !== null && $this->positions->holdIssue($issue, $scope) === null) {
                $left = $issue;
                $issue = $this->marks->issueOf($member, $mark);
                if ($issue?->equals($left) === true) {
                    throw ReadingNotFoundException::issue($issue);
                }
            }
            if ($issue === null) {
                return null;
            }
            if ($this->copies->best($issue, $scope) === null) {
                throw ReadingNotFoundException::issue($issue);
            }

            return $write();
        });
    }

    private function holdMember(Uuid $member): void
    {
        if (!$this->positions->holdMember($member)) {
            throw new NotFoundException('The member no longer exists.');
        }
    }
}
