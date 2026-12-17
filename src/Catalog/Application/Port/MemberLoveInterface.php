<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * A member's loves of the songs, albums, artists and movies they can see. Activity stores the
 * loves; Catalog decides which items the member can see and orders a set after a merge or deletion
 * of its item.
 */
interface MemberLoveInterface
{
    /**
     * The member's loved items of the kind that the scope can read, newest love first: a Song,
     * Album or Artist each, or a movie's MovieRow. The total counts only those items.
     */
    public function loved(Uuid $member, LoveKind $kind, LibraryReadScope $scope, SearchOptions $options): SearchResult;

    /**
     * @param list<PublicId> $items
     *
     * @return array<string, bool> whether the member loves each of the items the scope can read, by public ID; the others are absent
     */
    public function state(Uuid $member, LoveKind $kind, LibraryReadScope $scope, array $items): array;

    /**
     * Stores or removes the member's love of an item they can see. A repeated set keeps the first
     * love and its time; an unset of an item the member does not love changes nothing.
     *
     * @throws NotFoundException       when the member cannot see the item, or it no longer exists
     * @throws LoveMemberGoneException when the member's account was deleted while the set waited for it
     */
    public function set(Uuid $member, LoveKind $kind, LibraryReadScope $scope, PublicId $item, bool $loved): void;
}
