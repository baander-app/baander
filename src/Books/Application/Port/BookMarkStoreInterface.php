<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Domain\Model\BookMark;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Highlight;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MarkColor;
use DateTimeImmutable;

/**
 * Keeps the marks that members make in books. A write takes its locks as that of a position does: the member's
 * account, the book, and then the mark. Where one transaction locks positions and marks, the positions come first.
 */
interface BookMarkStoreInterface
{
    /** @return list<BookMark> the oldest first */
    public function inBook(Uuid $member, Uuid $book): array;

    /** Adds a bookmark, or answers the one that another device set at the place in the meantime. */
    public function addBookmark(Uuid $member, Uuid $book, Anchor $anchor, string $note, DateTimeImmutable $at): BookMark;

    public function addHighlight(Uuid $member, Uuid $book, Anchor $anchor, Highlight $highlight, string $note, DateTimeImmutable $at): BookMark;

    /** The public ID of the book that the member's mark is in; null when the member has no such mark. */
    public function bookOf(Uuid $member, PublicId $mark): ?PublicId;

    public function find(Uuid $member, PublicId $mark): ?BookMark;

    /**
     * The time of the change stays when nothing changed.
     *
     * @param string|null    $note  null leaves a stored note as it is, and an empty one removes it
     * @param MarkColor|null $color null leaves the color as it is; a bookmark has none
     */
    public function change(Uuid $member, PublicId $mark, ?string $note, ?MarkColor $color, DateTimeImmutable $at): ?BookMark;

    public function remove(Uuid $member, PublicId $mark): void;

    /** Locks all marks of books that the caller holds, for a write that changes or removes the marks. */
    public function holdAll(Uuid ...$books): void;

    /**
     * Moves every mark of one book to another. Two bookmarks of one member at one place become one with the notes
     * of both, the older first. The caller holds both books with holdAll().
     */
    public function join(Uuid $from, Uuid $into): void;
}
