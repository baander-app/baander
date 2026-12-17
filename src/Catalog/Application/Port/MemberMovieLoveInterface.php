<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface MemberMovieLoveInterface
{
    public function movies(Uuid $member, LibraryReadScope $scope, SearchOptions $options): SearchResult;

    /**
     * @param list<PublicId> $movies
     * @return array<string,bool>
     */
    public function state(Uuid $member, LibraryReadScope $scope, array $movies): array;

    /**
     * Stores or removes the member's love of a movie they can see. A repeated set keeps the first
     * love and its time; an unset of a movie the member does not love changes nothing.
     *
     * @throws NotFoundException       when the member cannot see the movie, or it no longer exists
     * @throws LoveMemberGoneException when the member's account was deleted while the set waited for it
     */
    public function set(Uuid $member, LibraryReadScope $scope, PublicId $movie, bool $favorited): void;
}
