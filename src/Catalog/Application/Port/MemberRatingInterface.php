<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Activity\Application\Exception\MemberGoneException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Sets a member's rating of a song, album or artist they can see. Activity stores the ratings;
 * Catalog finds the item and orders a set after a merge or deletion of it.
 */
interface MemberRatingInterface
{
    /**
     * @param int<0, 5> $rating 0 removes the member's rating, and changes nothing when there is none
     *
     * @throws NotFoundException   when no song, album or artist the member can see has the ID, or it no longer exists
     * @throws MemberGoneException when the member's account was deleted while the set waited for it
     */
    public function rate(Uuid $member, LibraryReadScope $scope, PublicId $item, int $rating): void;
}
