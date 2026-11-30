<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface MoviePeopleReadInterface
{
    public function searchMovies(SearchOptions $options, LibraryReadScope $scope): SearchResult;
}
