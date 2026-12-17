<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Artist;
use App\Catalog\Infrastructure\MemberLove;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MemberLoveListTest extends TestCase
{
    private const int LOVES = 230;

    /** @return iterable<string, array{int, int}> */
    public static function windows(): iterable
    {
        yield 'a page across the first batch boundary' => [80, 48];
        yield 'the last, partial page' => [192, 48];
        yield 'a page past the end' => [240, 48];
    }

    /**
     * Every tenth loved artist is outside the scope; the page and the total count only the others, across
     * batches of one hundred loves, in the order the member loved them.
     */
    #[DataProvider('windows')]
    public function testAPageCountsTheVisibleLovesAcrossBatches(int $offset, int $limit): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::restricted([Uuid::v7()]);
        $loved = array_map(static fn (int $n): Artist => Artist::create("Artist {$n}"), range(0, self::LOVES - 1));
        $visible = array_values(array_filter($loved, static fn (int $n): bool => $n % 10 !== 9, ARRAY_FILTER_USE_KEY));
        $requested = [];
        $loves = $this->createStub(LovePortInterface::class);
        $loves->method('page')->willReturnCallback(
            static function (Uuid $who, LoveKind $kind, int $from, int $count) use ($member, $loved, &$requested): array {
                self::assertSame([$member->toString(), LoveKind::Artist], [$who->toString(), $kind]);
                $requested[] = [$from, $count];

                return array_map(static fn (Artist $artist): Uuid => $artist->getId(), array_slice($loved, $from, $count));
            },
        );
        $artists = $this->createStub(ArtistPortInterface::class);
        $artists->method('findVisibleByUuids')->willReturnCallback(
            static function (array $ids, LibraryReadScope $readScope) use ($scope, $visible): array {
                self::assertSame($scope, $readScope);
                $wanted = array_flip(array_map(static fn (Uuid $id): string => $id->toString(), $ids));
                $found = [];
                // Newest artist first, so the page's order has to come from the loves.
                foreach (array_reverse($visible) as $artist) {
                    if (isset($wanted[$artist->getId()->toString()])) {
                        $found[$artist->getId()->toString()] = $artist;
                    }
                }

                return $found;
            },
        );
        $service = new MemberLove(
            $loves,
            $this->createStub(SongPortInterface::class),
            $this->createStub(AlbumPortInterface::class),
            $artists,
            $this->createStub(MoviePortInterface::class),
            $this->createStub(MovieDiscoveryReadInterface::class),
            $this->createStub(TransactionPortInterface::class),
        );

        $result = $service->loved($member, LoveKind::Artist, $scope, SearchOptions::create('', $limit, $offset));

        self::assertSame(
            array_map(static fn (Artist $artist): string => $artist->getName(), array_slice($visible, $offset, $limit)),
            array_map(static fn (Artist $artist): string => $artist->getName(), $result->getItems()),
        );
        self::assertSame(207, $result->getTotal());
        self::assertSame([[0, 100], [100, 100], [200, 100]], $requested);
    }
}
