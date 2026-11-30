<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Model\PersonalMovieCollection;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;

interface PersonalMovieCollectionRepositoryInterface
{
    public function findOwned(Uuid $owner, PublicId $id, bool $lock = false): ?PersonalMovieCollection;
    public function searchOwned(Uuid $owner, SearchOptions $options): SearchResult;
    public function save(PersonalMovieCollection $collection): void;
    public function delete(PersonalMovieCollection $collection): void;
}
