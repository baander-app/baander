<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\Exception\MemberGoneException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * A member's ratings of songs, albums and artists: at most one per member and item, from 1 to 5,
 * stamped with the time it was set. Catalog, which owns the items and decides what a member can
 * see, sets, removes and reads them through this port. An item's or a member's deletion removes
 * its ratings. No method answers for more than one member.
 */
interface RatingPortInterface
{
    /**
     * Stores the member's rating of the item in place of an earlier one and its time.
     *
     * The caller holds the item's row lock in the open transaction, as LovePortInterface::set()
     * requires it.
     *
     * @param int<1, 5> $rating
     *
     * @throws NotFoundException   when the item does not exist
     * @throws MemberGoneException when the member's account was deleted, also while the set waited for it
     */
    public function set(Uuid $member, RatingKind $kind, Uuid $item, int $rating): void;

    /** Removes the member's rating of the item; nothing happens when there is none. */
    public function unset(Uuid $member, RatingKind $kind, Uuid $item): void;

    /**
     * @param list<Uuid> $items
     *
     * @return array<string, int<1, 5>> the member's rating of each of the items they rated, by item ID
     */
    public function ratings(Uuid $member, RatingKind $kind, array $items): array;

    /**
     * @return list<Uuid> the albums the member rated and the scope can read: the best rating first, then the latest
     *                    and then the higher album ID; $limit of them after skipping $offset
     */
    public function bestAlbums(Uuid $member, LibraryReadScope $scope, int $offset, int $limit): array;
}
