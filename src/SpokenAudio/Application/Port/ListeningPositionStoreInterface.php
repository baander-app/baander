<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
use App\SpokenAudio\Domain\ValueObject\ListeningPlace;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use App\SpokenAudio\Domain\ValueObject\MemberPosition;
use DateTimeImmutable;

/** Every method that locks or writes needs the open transaction, in the order member, book or episode, position. */
interface ListeningPositionStoreInterface
{
    /**
     * Holds back a deletion of the account until the open transaction ends.
     *
     * @return bool whether the account exists
     */
    public function holdMember(Uuid $member): bool;

    /**
     * Holds back a deletion of the book, and a filing that gives its files to another one.
     *
     * @return ?Uuid null when the scope does not have the book
     */
    public function holdBook(PublicId $book, LibraryReadScope $scope): ?Uuid;

    /**
     * Holds back a deletion of the episode, and an import that gives it another file.
     *
     * @return ?Uuid null when the scope does not have the episode
     */
    public function holdEpisode(PublicId $episode, LibraryReadScope $scope): ?Uuid;

    /**
     * Stores the place, unless a newer report is stored. A finished item is a started one again.
     *
     * @param ListeningPlace $place  with the public ID of the file, which for an episode is its own
     * @param bool           $starts whether an item without a place gets this one; otherwise only a stored place changes
     */
    public function record(Uuid $member, ListenedItem $item, ListeningPlace $place, DateTimeImmutable $observedAt, bool $starts): void;

    /** Marks the item as finished and forgets the place, unless a newer report is stored. */
    public function finish(Uuid $member, ListenedItem $item, DateTimeImmutable $at): void;

    /**
     * Forgets the place and the mark, unless a newer report is stored. The time stays, so that a
     * report from before, which arrives late, does not bring them back.
     */
    public function reset(Uuid $member, ListenedItem $item, DateTimeImmutable $at): void;

    /** Null lets the book follow the member's default speed again. */
    public function setSpeed(Uuid $member, Uuid $book, ?ListeningSpeed $speed): void;

    /** The speed for an episode is that of its show. */
    public function find(Uuid $member, ListenedItem $item, BookTimeline $timeline): ListeningState;

    /**
     * Holds the books and then all positions in them, for a filing that changes which files they have.
     *
     * @param list<string> $books IDs
     *
     * @return list<MemberPosition>
     */
    public function holdOf(array $books): array;

    /**
     * Writes positions that {@see holdOf()} answered.
     *
     * @param list<MemberPosition> $changed
     * @param list<MemberPosition> $dropped those that went into another position of their member
     */
    public function rewrite(array $changed, array $dropped): void;
}
