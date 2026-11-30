<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Activity\Application\Port\MovieHistoryReadInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Infrastructure\MemberMovieHistory;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;

final class MemberMovieHistoryTest extends TestCase
{
    public function testAvailabilityIsAppliedBeforePagingAndCounting(): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::none();
        $hidden = new PublicId();
        $first = Movie::create(Uuid::v7(), 'First visible movie');
        $second = Movie::create(Uuid::v7(), 'Second visible movie');
        $history = $this->createMock(MovieHistoryReadInterface::class);
        $history->expects(self::once())->method('candidates')->with($member, 0, 100)
            ->willReturn([$hidden, $first->getPublicId(), $second->getPublicId()]);
        $movies = $this->createMock(MovieDiscoveryReadInterface::class);
        $movies->expects(self::once())->method('moviesByPublicIds')
            ->with([$hidden, $first->getPublicId(), $second->getPublicId()], $scope, $member)
            ->willReturn([self::row($first), self::row($second)]);

        $result = new MemberMovieHistory($history, $movies)->recent($member, $scope, SearchOptions::create('', 1, 1));

        self::assertSame(2, $result->getTotal());
        self::assertSame($second, $result->getItems()[0]['movie']);
    }

    public function testEmptyHistoryDoesNotReadTheCatalog(): void
    {
        $history = $this->createStub(MovieHistoryReadInterface::class);
        $history->method('candidates')->willReturn([]);
        $movies = $this->createMock(MovieDiscoveryReadInterface::class);
        $movies->expects(self::never())->method('moviesByPublicIds');

        self::assertTrue(new MemberMovieHistory($history, $movies)->recent(
            Uuid::v7(),
            LibraryReadScope::none(),
            SearchOptions::create(''),
        )->isEmpty());
    }

    /** @return array<string,mixed> */
    private static function row(Movie $movie): array
    {
        return [
            'movie' => $movie,
            'watched' => false,
            'progress' => null,
            'defaultVideoPublicId' => null,
            'videos' => [],
            'extras' => [],
            'libraryPublicId' => (new PublicId())->toString(),
            'metadataSource' => null,
        ];
    }
}
