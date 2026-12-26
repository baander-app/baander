<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\RatingKind;
use App\Activity\Infrastructure\Doctrine\RatingStore;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\InsertsCatalogItems;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

/** The rating store against the migrated schema, inside the test's transaction. */
final class RatingStoreTest extends TestCase
{
    use InsertsCatalogItems;

    private MockClock $clock;
    private RatingStore $ratings;
    private Uuid $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-01 10:00:00.123456+00:00');
        $this->ratings = new RatingStore($this->entityManager, $this->clock);
        $this->member = $this->createTestUser()->getId();
    }

    public function testASecondSetReplacesTheRatingAndItsTime(): void
    {
        $song = $this->song();

        $this->ratings->set($this->member, RatingKind::Song, $song, 4);
        self::assertSame([[$song->toString(), 4, '2026-12-01 10:00:00.123456+00']], $this->ratingsOf('song'));

        $this->clock->modify('+1 day');
        $this->ratings->set($this->member, RatingKind::Song, $song, 2);
        self::assertSame([[$song->toString(), 2, '2026-12-02 10:00:00.123456+00']], $this->ratingsOf('song'));
    }

    public function testAnUnsetRemovesTheOneRatingItNames(): void
    {
        $album = $this->album($this->library());
        $artist = $this->artist();
        $this->ratings->set($this->member, RatingKind::Album, $album, 5);
        $this->ratings->set($this->member, RatingKind::Artist, $artist, 3);

        $this->ratings->unset($this->member, RatingKind::Album, $album);
        $this->ratings->unset($this->member, RatingKind::Album, $album);

        self::assertSame([], $this->ratingsOf('album'));
        self::assertSame([$artist->toString() => 3], $this->ratings->ratings($this->member, RatingKind::Artist, [$artist]));
    }

    public function testOnlyTheMembersOwnRatingsOfTheItemsAskedAboutAreRead(): void
    {
        [$rated, $unrated, $ratedByOther, $notAsked] = [$this->song(), $this->song(), $this->song(), $this->song()];
        $this->ratings->set($this->member, RatingKind::Song, $rated, 5);
        $this->ratings->set($this->member, RatingKind::Song, $notAsked, 1);
        $this->ratings->set($this->createTestUser()->getId(), RatingKind::Song, $ratedByOther, 2);

        self::assertSame([$rated->toString() => 5], $this->ratings->ratings($this->member, RatingKind::Song, [$rated, $unrated, $ratedByOther]));
        self::assertSame([], $this->ratings->ratings($this->member, RatingKind::Song, []));
        self::assertSame([], $this->ratings->ratings($this->member, RatingKind::Album, [$rated]));
    }

    public function testARatingOfAnItemThatDoesNotExistIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->ratings->set($this->member, RatingKind::Artist, Uuid::v7(), 3);
    }

    public function testARatingOfAMemberWithoutAnAccountReportsTheMemberGone(): void
    {
        $this->expectException(MemberGoneException::class);

        $this->ratings->set(Uuid::v7(), RatingKind::Song, $this->song(), 3);
    }

    /** @return iterable<string, array{RatingKind, int}> */
    public static function ratingsOutOfRange(): iterable
    {
        foreach (RatingKind::cases() as $kind) {
            yield $kind->name . ' 0' => [$kind, 0];
            yield $kind->name . ' 6' => [$kind, 6];
        }
    }

    #[DataProvider('ratingsOutOfRange')]
    public function testTheTablesRefuseARatingOutsideOneToFive(RatingKind $kind, int $rating): void
    {
        $item = match ($kind) {
            RatingKind::Song => $this->song(),
            RatingKind::Album => $this->album($this->library()),
            RatingKind::Artist => $this->artist(),
        };

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/chk_' . strtolower($kind->name) . '_ratings_rating/');

        $this->ratings->set($this->member, $kind, $item, $rating);
    }

    public function testTheDeletionOfAnItemOrAMemberRemovesItsRatings(): void
    {
        $other = $this->createTestUser()->getId();
        $song = $this->song();
        $album = $this->album($this->library());
        $artist = $this->artist();
        $keptArtist = $this->artist();
        foreach ([$this->member, $other] as $member) {
            $this->ratings->set($member, RatingKind::Song, $song, 5);
            $this->ratings->set($member, RatingKind::Album, $album, 4);
            $this->ratings->set($member, RatingKind::Artist, $artist, 3);
            $this->ratings->set($member, RatingKind::Artist, $keptArtist, 2);
        }

        $connection = $this->entityManager->getConnection();
        foreach (['songs' => $song, 'albums' => $album, 'artists' => $artist, 'users' => $other] as $table => $id) {
            $connection->executeStatement("DELETE FROM {$table} WHERE id = ?", [$id->toString()]);
        }

        self::assertSame([], $this->ratingsOf('song'));
        self::assertSame([], $this->ratingsOf('album'));
        self::assertSame([[$keptArtist->toString(), 2, '2026-12-01 10:00:00.123456+00']], $this->ratingsOf('artist'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM artist_ratings'));
    }

    public function testTheBestAlbumsComeByRatingThenTimeThenIdAndTheirPagesJoinToTheWholeList(): void
    {
        $library = $this->library();
        $albums = array_map(fn (): Uuid => $this->album($library), range(1, 5));
        usort($albums, static fn (Uuid $one, Uuid $other): int => strcmp($one->toBinary(), $other->toBinary()));
        [$good, $tiedLow, $tiedHigh, $latestBest, $unrated] = $albums;
        $this->ratings->set($this->member, RatingKind::Album, $tiedHigh, 5);
        $this->ratings->set($this->member, RatingKind::Album, $tiedLow, 5);
        $this->clock->modify('+1 hour');
        $this->ratings->set($this->member, RatingKind::Album, $latestBest, 5);
        $this->clock->modify('+1 hour');
        $this->ratings->set($this->member, RatingKind::Album, $good, 4);
        $this->ratings->set($this->createTestUser()->getId(), RatingKind::Album, $unrated, 5);

        $best = $this->ratings->bestAlbums($this->member, LibraryReadScope::unrestricted(), 0, 10);

        self::assertEquals([$latestBest, $tiedHigh, $tiedLow, $good], $best);
        $pages = array_map(fn (int $offset): array => $this->ratings->bestAlbums($this->member, LibraryReadScope::unrestricted(), $offset, 1), range(0, 4));
        self::assertEquals($best, array_merge(...$pages));
    }

    public function testTheBestAlbumsLeaveOutLibrariesTheScopeCannotReadWithoutShiftingAPage(): void
    {
        [$readable, $hidden] = [$this->library(), $this->library()];
        [$third, $second, $first] = [$this->album($readable), $this->album($hidden), $this->album($readable)];
        foreach ([[$third, 1], [$second, 3], [$first, 5]] as [$album, $rating]) {
            $this->ratings->set($this->member, RatingKind::Album, $album, $rating);
        }
        $scope = LibraryReadScope::restricted([$readable]);

        self::assertEquals([$first, $third], $this->ratings->bestAlbums($this->member, $scope, 0, 10));
        self::assertEquals([$third], $this->ratings->bestAlbums($this->member, $scope, 1, 1));
    }

    /** @return list<array{string, int, string}> the item, rating and time of each of the member's ratings of the kind */
    private function ratingsOf(string $kind): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], (int) $row[1], (string) $row[2]],
            $this->entityManager->getConnection()->fetchAllNumeric(
                "SELECT {$kind}_id, rating, rated_at FROM {$kind}_ratings WHERE user_id = ? ORDER BY {$kind}_id",
                [$this->member->toString()],
            ),
        );
    }
}
