<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Application\Query\ReadingState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

/**
 * Keeps where members stand in issues. Every write takes its locks in one order: the member's
 * account, the issue, the position. An account deletion holds the account before the positions.
 */
interface ReadingPositionStoreInterface
{
    /**
     * Holds back a deletion of the account until the open transaction ends.
     *
     * @return bool whether the account exists
     */
    public function holdMember(Uuid $member): bool;

    /**
     * Holds back a deletion of the issue, and a join that empties or fills it.
     *
     * @return Uuid|null null when the scope does not have the issue
     */
    public function holdIssue(PublicId $issue, LibraryReadScope $scope): ?Uuid;

    /**
     * Stores a page, or that the issue was read, unless a newer report is stored. A page keeps the
     * time at which the issue was read before.
     */
    public function record(Uuid $member, Uuid $issue, ReadingState $state, DateTimeImmutable $observedAt): void;

    /**
     * Forgets the page and the reading, unless a newer report is stored. The time stays, so that a
     * report from before, which arrives late, does not bring them back.
     */
    public function markUnread(Uuid $member, Uuid $issue, DateTimeImmutable $at): void;

    public function find(Uuid $member, Uuid $issue): ReadingState;

    /** Locks the issues and then all positions in them, for a write that changes or removes the positions. */
    public function holdAll(Uuid ...$issues): void;

    /**
     * Moves every position of one issue to another. Of two positions of one member the later stays,
     * and the issue counts as read when it was read in either. The caller holds both with holdAll().
     */
    public function join(Uuid $from, Uuid $into): void;
}
