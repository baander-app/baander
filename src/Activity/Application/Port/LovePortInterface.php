<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\Exception\MemberGoneException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A member's loves of songs, albums, artists, movies, magazine titles and books: at most one per member
 * and item, stamped with the time it was set. Catalog, Reading for titles and Books for books own the
 * items and decide what a member can see; they set, unset and list the loves through this port. An
 * item's or a member's deletion removes its loves.
 */
interface LovePortInterface
{
    /**
     * Loves the item for the member unless the member loves it already, which keeps that love and
     * its time. A love of the same item that another transaction has stored and not committed is
     * waited for, then kept if it commits.
     *
     * The caller holds the item's row lock in the open transaction: a song FOR SHARE, an album,
     * artist, movie, title or book FOR KEY SHARE. A merge or deletion of the item then commits first, and the
     * caller finds the item gone, rather than meeting this insert in a deadlock.
     *
     * @throws NotFoundException       when the item does not exist
     * @throws MemberGoneException when the member's account was deleted, also while the set waited for it
     */
    public function set(Uuid $member, LoveKind $kind, Uuid $item): void;

    /** Removes the member's love of the item; nothing happens when there is none. */
    public function unset(Uuid $member, LoveKind $kind, Uuid $item): void;

    /**
     * @param list<Uuid> $items
     *
     * @return array<string, DateTimeImmutable> when the member loved each of the items they love, by item ID
     */
    public function lovedAt(Uuid $member, LoveKind $kind, array $items): array;

    /**
     * @return list<Uuid> the items of the kind the member loves, newest love first and, among loves
     *                    of one time, by item ID descending; $limit of them after skipping $offset
     */
    public function page(Uuid $member, LoveKind $kind, int $offset, int $limit): array;

    /**
     * Points the loves of $source at $target inside the caller's transaction, which holds both items FOR UPDATE. A
     * member who loves both keeps the love of $target and its time.
     */
    public function move(LoveKind $kind, Uuid $source, Uuid $target): void;
}
