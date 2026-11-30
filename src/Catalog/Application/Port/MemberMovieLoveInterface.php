<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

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

    public function set(Uuid $member, LibraryReadScope $scope, PublicId $movie, bool $favorited): void;
}
