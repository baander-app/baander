<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Domain\Model\PageMark;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Keeps the marks that members make on pages. A write takes its locks as that of a reading position
 * does: the member's account, the issue, and then the mark. Where one transaction locks positions and
 * marks, the positions come first.
 */
interface PageMarkStoreInterface
{
    public function hasBookmark(Uuid $member, Uuid $issue, int $page): bool;

    public function count(Uuid $member, Uuid $issue): int;

    /**
     * Adds the bookmark of the page unless there is one. The time of the change stays when nothing changed.
     *
     * @param string|null $note null leaves a stored note as it is, and an empty one removes it
     */
    public function setBookmark(Uuid $member, Uuid $issue, int $page, ?string $note, DateTimeImmutable $at): PageMark;

    public function removeBookmark(Uuid $member, Uuid $issue, int $page): void;

    /** Locks all marks of issues that the caller holds, for a write that changes or removes the marks. */
    public function holdAll(Uuid ...$issues): void;

    /**
     * Moves every mark of one issue to another. Two bookmarks of one member on one page become one with
     * the notes of both, the older first. The caller holds both issues with holdAll().
     */
    public function join(Uuid $from, Uuid $into): void;
}
