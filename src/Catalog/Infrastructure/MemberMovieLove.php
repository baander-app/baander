<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Activity\Application\Port\MovieLovePortInterface;
use App\Catalog\Application\Port\MemberMovieLoveInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class MemberMovieLove implements MemberMovieLoveInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MovieLovePortInterface $love,
        private MovieDiscoveryReadInterface $movies,
    ) {}

    public function movies(Uuid $member, LibraryReadScope $scope, SearchOptions $options): SearchResult
    {
        $items = [];
        $total = 0;
        $offset = 0;
        do {
            $candidates = $this->love->candidates($member, $offset, self::BATCH_SIZE);
            if ($candidates === []) {
                break;
            }
            foreach ($this->movies->moviesByPublicIds($candidates, $scope, $member) as $movie) {
                if ($total >= $options->getOffset() && count($items) < $options->getLimit()) {
                    $items[] = $movie;
                }
                ++$total;
            }
            $offset += count($candidates);
        } while (count($candidates) === self::BATCH_SIZE);

        return SearchResult::create($items, $total);
    }

    public function state(Uuid $member, LibraryReadScope $scope, array $movies): array
    {
        if ($movies === []) {
            return [];
        }
        $visible = $this->movies->moviesByPublicIds($movies, $scope, $member);
        $publicIds = [];
        foreach ($visible as $row) {
            $movie = $row['movie'];
            $publicIds[$movie->getId()->toString()] = $movie->getPublicId()->toString();
        }
        if ($publicIds === []) {
            return [];
        }

        $movieIds = array_map(static fn (array $row): Uuid => $row['movie']->getId(), $visible);
        $lovedIds = $this->love->lovedMovieIds($member, $movieIds);
        $favorites = array_fill_keys($lovedIds, true);
        $state = [];
        foreach ($publicIds as $id => $publicId) {
            $state[$publicId] = isset($favorites[$id]);
        }

        return $state;
    }

    public function set(Uuid $member, LibraryReadScope $scope, PublicId $movie, bool $favorited): void
    {
        $visible = $this->movies->moviesByPublicIds([$movie], $scope, $member);
        if ($visible === []) {
            throw new NotFoundException('Movie not found.');
        }
        $this->love->set($member, $visible[0]['movie']->getId(), $favorited);
    }
}
