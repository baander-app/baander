<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\IssueCopyResolverInterface;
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
            if (!$this->positions->holdMember($member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $id = $this->positions->holdIssue($issue, $scope);
            $copy = $this->copies->best($issue, $scope);
            if ($id === null || $copy === null) {
                throw ReadingNotFoundException::issue($issue);
            }

            return $write($id, $copy);
        });
    }
}
