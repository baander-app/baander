<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Activity\Application\Port\MovieHistoryReadInterface;
use App\Catalog\Application\Port\MemberMovieHistoryReadInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class MemberMovieHistory implements MemberMovieHistoryReadInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MovieHistoryReadInterface $history,
        private MovieDiscoveryReadInterface $movies,
    ) {}

    public function recent(Uuid $member, LibraryReadScope $scope, SearchOptions $options): SearchResult
    {
        $items = [];
        $total = 0;
        $offset = 0;
        do {
            $candidates = $this->history->candidates($member, $offset, self::BATCH_SIZE);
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
}
