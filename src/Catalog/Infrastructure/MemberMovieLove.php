<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Catalog\Application\Port\MemberMovieLoveInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Domain\Model\Movie;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class MemberMovieLove implements MemberMovieLoveInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private LovePortInterface $loves,
        private MovieDiscoveryReadInterface $movies,
        private MoviePortInterface $catalog,
        private TransactionPortInterface $transaction,
    ) {}

    public function movies(Uuid $member, LibraryReadScope $scope, SearchOptions $options): SearchResult
    {
        $items = [];
        $total = 0;
        $offset = 0;
        do {
            $loved = $this->loves->page($member, LoveKind::Movie, $offset, self::BATCH_SIZE);
            foreach ($this->movies->moviesByIds($loved, $scope, $member) as $movie) {
                if ($total >= $options->getOffset() && count($items) < $options->getLimit()) {
                    $items[] = $movie;
                }
                ++$total;
            }
            $offset += count($loved);
        } while (count($loved) === self::BATCH_SIZE);

        return SearchResult::create($items, $total);
    }

    public function state(Uuid $member, LibraryReadScope $scope, array $movies): array
    {
        if ($movies === []) {
            return [];
        }
        $visible = array_column($this->movies->moviesByPublicIds($movies, $scope, $member), 'movie');
        $loved = $this->loves->lovedAmong($member, LoveKind::Movie, array_map(static fn (Movie $movie): Uuid => $movie->getId(), $visible))
            |> (static fn (array $ids): array => array_map(static fn (Uuid $id): string => $id->toString(), $ids))
            |> array_flip(...);
        $state = [];
        foreach ($visible as $movie) {
            $state[$movie->getPublicId()->toString()] = isset($loved[$movie->getId()->toString()]);
        }

        return $state;
    }

    public function set(Uuid $member, LibraryReadScope $scope, PublicId $movie, bool $favorited): void
    {
        $id = $this->visible($member, $scope, $movie);
        if (!$favorited) {
            $this->loves->unset($member, LoveKind::Movie, $id);

            return;
        }
        $this->transaction->run(function () use ($member, $id): void {
            // A deletion of the movie that held the row first has committed when the lock is granted.
            if (!$this->catalog->lockForLove($id)) {
                throw new NotFoundException('Movie not found.');
            }
            $this->loves->set($member, LoveKind::Movie, $id);
        });
    }

    private function visible(Uuid $member, LibraryReadScope $scope, PublicId $movie): Uuid
    {
        $visible = $this->movies->moviesByPublicIds([$movie], $scope, $member);
        if ($visible === []) {
            throw new NotFoundException('Movie not found.');
        }

        return $visible[0]['movie']->getId();
    }
}
