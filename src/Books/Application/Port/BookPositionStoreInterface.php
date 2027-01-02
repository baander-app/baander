<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Domain\ValueObject\Anchor;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

/**
 * Keeps where members stand in books. Every write takes its locks in one order: the member's account, the book,
 * the position. An account deletion holds the account before the positions.
 */
interface BookPositionStoreInterface
{
    /**
     * Holds back a deletion of the account until the open transaction ends.
     *
     * @return bool whether the account exists
     */
    public function holdMember(Uuid $member): bool;

    /**
     * Holds back a deletion of the book, and a join that empties or fills it.
     *
     * @return Uuid|null null when the scope does not have the book
     */
    public function holdBook(PublicId $book, LibraryReadScope $scope): ?Uuid;

    /**
     * Stores a place, unless a newer report is stored. The time at which the book was read before stays.
     *
     * @param int $charactersBefore  how many one reads before the place, for the share of the book in lists
     * @param int $charactersInSight how many from there to the end of what was in sight, which count as read, too
     */
    public function recordPlace(Uuid $member, Uuid $book, Anchor $anchor, int $charactersBefore, int $charactersInSight, DateTimeImmutable $observedAt): void;

    /** Stores that the book was read, unless a newer report is stored. It opens at its beginning again. */
    public function recordRead(Uuid $member, Uuid $book, DateTimeImmutable $observedAt): void;

    /**
     * Forgets the place and the reading, unless a newer report is stored. The time stays, so that a report from
     * before, which arrives late, does not bring them back.
     */
    public function markUnread(Uuid $member, Uuid $book, DateTimeImmutable $at): void;

    public function find(Uuid $member, Uuid $book): StoredPosition;

    /** Locks the books and then all positions in them, for a write that changes or removes the positions. */
    public function holdAll(Uuid ...$books): void;

    /**
     * Moves every position of one book to another. Of two positions of one member the later stays, and the book
     * counts as read when it was read in either. The caller holds both with holdAll().
     */
    public function join(Uuid $from, Uuid $into): void;
}
