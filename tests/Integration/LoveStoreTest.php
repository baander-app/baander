<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\InsertsCatalogItems;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use Symfony\Component\Clock\MockClock;

/**
 * The love store against the migrated schema, inside the test's transaction: the love tables'
 * keys, foreign keys and timestamps as PostgreSQL holds them.
 */
final class LoveStoreTest extends TestCase
{
    use InsertsCatalogItems;

    private MockClock $clock;
    private LoveStore $loves;
    private Uuid $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-11-01 10:00:00.123456+00:00');
        $this->loves = new LoveStore($this->entityManager, $this->clock);
        $this->member = $this->createTestUser()->getId();
    }

    /** A set stores one love at the set's time; a second set later leaves that love and its time. */
    public function testASetStoresOneLoveAtItsTimeAndASecondSetLeavesIt(): void
    {
        $song = $this->song();

        $this->loves->set($this->member, LoveKind::Song, $song);
        $this->clock->modify('+1 day');
        $this->loves->set($this->member, LoveKind::Song, $song);

        self::assertSame([[$song->toString(), '2026-11-01 10:00:00.123456+00']], $this->lovesOf('song'));
    }

    /** Each kind keeps its loves apart, and an unset removes the one love it names. */
    public function testAnUnsetRemovesTheLoveAndLeavesTheMembersOthers(): void
    {
        $album = $this->album($this->library());
        $artist = $this->artist();
        $movie = $this->movie();
        $this->loves->set($this->member, LoveKind::Album, $album);
        $this->loves->set($this->member, LoveKind::Artist, $artist);
        $this->loves->set($this->member, LoveKind::Movie, $movie);

        $this->loves->unset($this->member, LoveKind::Artist, $artist);

        self::assertSame([[$album->toString(), '2026-11-01 10:00:00.123456+00']], $this->lovesOf('album'));
        self::assertSame([], $this->lovesOf('artist'));
        self::assertSame([[$movie->toString(), '2026-11-01 10:00:00.123456+00']], $this->lovesOf('movie'));
    }

    public function testATitleIsLovedLikeEveryOtherItem(): void
    {
        $title = Uuid::v7();
        $this->entityManager->getConnection()->insert('publications', [
            'id' => $title->toString(),
            'public_id' => str_repeat('p', 21),
            'library_id' => $this->library()->toString(),
            'title_key' => 'sample weekly',
            'title' => 'Sample Weekly',
            'title_locked' => 'false',
            'created_at' => '2026-11-01 10:00:00+00',
            'updated_at' => '2026-11-01 10:00:00+00',
        ]);

        $this->loves->set($this->member, LoveKind::Publication, $title);

        self::assertSame([[$title->toString(), '2026-11-01 10:00:00.123456+00']], $this->lovesOf('publication'));
        self::assertEquals([$title], $this->loves->page($this->member, LoveKind::Publication, 0, 10));
        self::assertSame([$title->toString()], array_keys($this->loves->lovedAt($this->member, LoveKind::Publication, [$title])));
        $this->loves->unset($this->member, LoveKind::Publication, $title);
        self::assertSame([], $this->lovesOf('publication'));
    }

    public function testAnUnsetOfAnItemTheMemberNeverLovedDoesNothing(): void
    {
        $this->loves->unset($this->member, LoveKind::Song, $this->song());

        self::assertSame([], $this->lovesOf('song'));
    }

    public function testASetOfAnItemThatDoesNotExistIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->loves->set($this->member, LoveKind::Album, Uuid::v7());
    }

    public function testASetForAMemberWithoutAnAccountReportsTheMemberGone(): void
    {
        $this->expectException(MemberGoneException::class);

        $this->loves->set(Uuid::v7(), LoveKind::Song, $this->song());
    }

    /** Only the member's own loves of the kind count, of the items asked about, each with its time. */
    public function testTheTimesOfTheItemsOfTheKindTheMemberLovesAreRead(): void
    {
        [$loved, $unloved, $lovedByOther, $notAsked] = [$this->song(), $this->song(), $this->song(), $this->song()];
        $other = $this->createTestUser()->getId();
        $this->loves->set($this->member, LoveKind::Song, $loved);
        $time = $this->clock->now();
        $this->clock->modify('+1 hour');
        $this->loves->set($this->member, LoveKind::Song, $notAsked);
        $this->loves->set($other, LoveKind::Song, $lovedByOther);

        $lovedAt = $this->loves->lovedAt($this->member, LoveKind::Song, [$loved, $unloved, $lovedByOther]);

        self::assertSame([$loved->toString() => $time->getTimestamp()], array_map(static fn (DateTimeImmutable $at): int => $at->getTimestamp(), $lovedAt));
        self::assertSame([], $this->loves->lovedAt($this->member, LoveKind::Song, []));
        self::assertSame([], $this->loves->lovedAt($this->member, LoveKind::Album, [$loved]));
    }

    /**
     * A page lists the newest love first and, among loves of one time, the higher item ID first;
     * the offset and limit cut it, and another member's loves never appear.
     */
    public function testAPageListsTheNewestLoveFirstBreaksTiesByItemIdAndHonoursOffsetAndLimit(): void
    {
        $library = $this->library();
        [$oldest, $tiedLow, $tiedHigh, $newest] = $this->ascending([$this->album($library), $this->album($library), $this->album($library), $this->album($library)]);
        $this->loves->set($this->member, LoveKind::Album, $oldest);
        $this->clock->modify('+1 hour');
        $this->loves->set($this->member, LoveKind::Album, $tiedHigh);
        $this->loves->set($this->member, LoveKind::Album, $tiedLow);
        $this->clock->modify('+1 hour');
        $this->loves->set($this->member, LoveKind::Album, $newest);
        $this->loves->set($this->createTestUser()->getId(), LoveKind::Album, $this->album($library));

        self::assertEquals([$newest, $tiedHigh, $tiedLow, $oldest], $this->loves->page($this->member, LoveKind::Album, 0, 10));
        self::assertEquals([$tiedHigh, $tiedLow], $this->loves->page($this->member, LoveKind::Album, 1, 2));
        self::assertSame([], $this->loves->page($this->member, LoveKind::Album, 4, 2));
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<Uuid> the IDs in the order PostgreSQL sorts them
     */
    private function ascending(array $ids): array
    {
        usort($ids, static fn (Uuid $one, Uuid $other): int => strcmp($one->toBinary(), $other->toBinary()));

        return $ids;
    }

    /** @return list<array{string, string}> the item and time of each of the member's loves of the kind, by item */
    private function lovesOf(string $kind): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], (string) $row[1]],
            $this->entityManager->getConnection()->fetchAllNumeric(
                "SELECT {$kind}_id, loved_at FROM {$kind}_loves WHERE user_id = ? ORDER BY {$kind}_id",
                [$this->member->toString()],
            ),
        );
    }
}
