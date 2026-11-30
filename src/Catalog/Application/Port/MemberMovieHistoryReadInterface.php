<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface MemberMovieHistoryReadInterface
{
    public function recent(Uuid $member, LibraryReadScope $scope, SearchOptions $options): SearchResult;
}
