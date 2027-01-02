<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Port\LoveKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\ArtistMergeRace;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Fixtures\Catalog\MemberLoveRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A member's love is set through the member love service. It reads the item the member can see,
 * then in one transaction locks the item's row, a song FOR SHARE and an album FOR KEY SHARE, and
 * inserts the love with ON CONFLICT DO NOTHING on the key (item, member), which allows one love per
 * member and item.
 *
 * Under READ COMMITTED the insert waits for a transaction that holds an uncommitted love under the
 * key: once that commits, the set stores nothing and the member keeps the committed love and its
 * time; once it rolls back, the set stores its own. The insert's foreign key check of the member
 * waits for an account deletion that holds the member's row, and once it commits the service
 * reports the member gone. The row lock waits for an album merge that holds the item, so a set of
 * the album the merge deletes, or of a song it folds into the target's copy of the same file,
 * answers not found once the merge commits, and the merge completes. FOR KEY SHARE would not wait
 * for the merge's FOR NO KEY UPDATE lock of a song, and a set that then waited on the love the
 * fold moves would hold the lock the merge's delete of the song needs.
 *
 * Each test holds the competing change uncommitted in the test session, or holds a merge back in a
 * child process, while the set runs in another child, waits until the set waits for that session,
 * then lets it end. The tables copy the migrated ones without their PGroonga indexes or triggers;
 * the foreign keys the races meet on are added back.
 */
final class LoveSetRaceTest extends TestCase
{
    private const string FIRST_SET_AT = '2026-11-01 10:00:00.123456+00';

    private Connection $writer;
    private int $writerPid;
    private Connection $observer;
    private string $schema;
    private string $tag;
    /** @var array{library: string, target: string, source: string, kept: string, moved: string, duplicate: string, cover: string, coverFile: string} */
    private array $seed;
    private string $member;
    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->tag = random_bytes(4) |> bin2hex(...);
        $this->schema = 'love_set_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // A waiting lock or insert sees the competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        AlbumMergeRace::copyTables($this->observer);
        $this->seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $this->member = AlbumMergeRace::member($this->observer);

        $this->writer = ArtistImportIdentityRace::connect($this->schema);
        $this->writerPid = (int) $this->writer->fetchOne('SELECT pg_backend_pid()');
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        foreach ($this->children as $child) {
            // The test failed while the child ran; its own failure is the one to report.
            try {
                ArtistImportIdentityRace::finish($child);
            } catch (\RuntimeException|\JsonException) {
            }
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
        $coverDirectory = isset($this->tag) ? AlbumMergeRace::storage() . '/images/album/' . $this->tag : null;
        if ($coverDirectory !== null && is_dir($coverDirectory)) {
            array_map(unlink(...), glob($coverDirectory . '/*') ?: []);
            rmdir($coverDirectory);
        }
    }

    public function testASetThatWaitedOnAnUncommittedSetOfTheSameLoveStoresNothingOnceItCommits(): void
    {
        $this->writer->beginTransaction();
        $this->firstSet();

        $set = $this->startSet('song', $this->seed['moved']);
        self::assertSame('transactionid', BlockedLockWait::await($this->observer, $set, $this->writerPid)['waitsOn'], 'The set waits for the other set to end.');
        $this->writer->commit();

        self::assertSame(['set' => true], $this->finish($set));
        self::assertSame([[$this->seed['moved'], self::FIRST_SET_AT]], $this->loves('song'));
    }

    public function testASetThatWaitedOnASetThatRolledBackStoresItsOwnLove(): void
    {
        $this->writer->beginTransaction();
        $this->firstSet();

        $set = $this->startSet('song', $this->seed['moved']);
        self::assertSame('transactionid', BlockedLockWait::await($this->observer, $set, $this->writerPid)['waitsOn'], 'The set waits for the other set to end.');
        $this->writer->rollBack();

        self::assertSame(['set' => true], $this->finish($set));
        $loves = $this->loves('song');
        self::assertCount(1, $loves);
        self::assertNotSame(self::FIRST_SET_AT, $loves[0][1], 'The love is the waiting set\'s own.');
    }

    public function testASetThatWaitedOnTheDeletionOfItsMembersAccountReportsTheMemberGone(): void
    {
        $this->writer->beginTransaction();
        self::assertSame(1, $this->writer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member]));

        $set = $this->startSet('song', $this->seed['moved']);
        self::assertSame('transactionid', BlockedLockWait::await($this->observer, $set, $this->writerPid)['waitsOn'], 'The set\'s check of the member waits for the deletion to end.');
        $this->writer->commit();

        self::assertSame(['memberGone' => true], $this->finish($set));
        self::assertSame([], $this->loves('song'));
    }

    /**
     * The merge holds the source album's row FOR UPDATE and deletes it. The set waits at its lock
     * of the album, before it inserts anything, and finds the album gone once the merge commits.
     */
    public function testASetOfTheAlbumAMergeDeletesWaitsAtTheAlbumAndAnswersNotFound(): void
    {
        $set = null;
        $merged = AlbumMergeRace::merge(
            ArtistImportIdentityRace::entityManager($this->writer),
            $this->seed['target'],
            $this->seed['source'],
            function () use (&$set): void {
                $set = $this->startSet('album', $this->seed['source']);
                $waiting = BlockedLockWait::await($this->observer, $set, $this->writerPid);
                self::assertSame('transactionid', $waiting['waitsOn'], 'The set waits for the merge to end.');
                self::assertStringStartsWith('SELECT 1 FROM albums', $this->statementOf($waiting['pid']));
            },
        );

        self::assertSame(['merged' => $this->seed['target']], $merged);
        self::assertNotNull($set);
        self::assertSame(['notFound' => true], $this->finish($set));
        self::assertSame([], $this->loves('album'));
    }

    /** @return iterable<string, array{bool, 'love'|'rating'}> whether the artist is merged rather than removed, and the mark set meanwhile */
    public static function artistsThatGo(): iterable
    {
        yield 'a love of an artist that is merged' => [true, 'love'];
        yield 'a love of an artist that is removed' => [false, 'love'];
        yield 'a rating of an artist that is removed' => [false, 'rating'];
    }

    /** @param 'love'|'rating' $mark */
    #[DataProvider('artistsThatGo')]
    public function testASetOfAnArtistThatGoesWaitsAtTheArtistAndAnswersNotFound(bool $merged, string $mark): void
    {
        [$gone, $kept] = array_map(fn (string $name): string => MatchApplyRace::insertArtist($this->observer, $name . ' ' . $this->tag), ['HeadHunterz', 'Headhunterz']);
        $merges = ArtistImportIdentityRace::entityManager($this->writer) |> ArtistMergeRace::merges(...);

        $this->writer->beginTransaction();
        $merges->lockInIdOrder([Uuid::fromString($gone), Uuid::fromString($kept)]);
        $removal = $merged ? $merges->merge(Uuid::fromString($gone), Uuid::fromString($kept)) : $merges->remove(Uuid::fromString($gone));
        self::assertSame([], $removal->imagesToDiscard);
        $set = $this->startSet('artist', $gone, $mark);
        $waiting = BlockedLockWait::await($this->observer, $set, $this->writerPid);
        self::assertStringStartsWith('SELECT 1 FROM artists', $this->statementOf($waiting['pid']));
        $this->writer->commit();

        self::assertSame(['notFound' => true], $this->finish($set));
        self::assertSame(0, (int) $this->observer->fetchOne(sprintf('SELECT count(*) FROM artist_%ss', $mark)));
    }

    /**
     * The member loves the source's copy of a song the target holds. The merge locks every song of
     * both albums FOR NO KEY UPDATE, then waits at a playlist that holds the copy, which the test
     * session holds. A set of the copy now waits for the merge at its lock of the song. Once the
     * playlist is free, the merge folds the copy into the target's song, the member's love with
     * it, deletes the copy and commits; the set finds the copy gone.
     */
    public function testASetOfASongAMergeFoldsWaitsForTheMergeWhichCompletesAndAnswersNotFound(): void
    {
        AlbumMergeRace::love($this->observer, 'song', $this->member, $this->seed['duplicate'], self::FIRST_SET_AT);

        $this->setWhileAMergeFoldsTheSong('love');

        self::assertSame([[$this->seed['kept'], self::FIRST_SET_AT]], $this->loves('song'));
    }

    /** A rating takes the same lock: the moved rating stays, and the set stores none for the copy. */
    public function testARatingOfASongAMergeFoldsWaitsForTheMergeWhichCompletesAndAnswersNotFound(): void
    {
        AlbumMergeRace::rate($this->observer, 'song', $this->member, $this->seed['duplicate'], 2);

        $this->setWhileAMergeFoldsTheSong('rating');

        self::assertSame(
            [[$this->seed['kept'], 2]],
            $this->observer->fetchAllNumeric('SELECT song_id, rating FROM song_ratings WHERE user_id = ?', [$this->member]),
        );
    }

    /**
     * The merge has moved the member's rating of the source album to the target when they rate the
     * target, whose row the merge holds in a mode a rating passes. The set waits for the moved
     * rating and replaces it once the merge commits.
     */
    public function testARatingOfTheTargetWaitsForTheRatingAMergeMovedThereAndReplacesIt(): void
    {
        AlbumMergeRace::rate($this->observer, 'album', $this->member, $this->seed['source'], 2);
        $set = null;
        $merged = AlbumMergeRace::merge(
            ArtistImportIdentityRace::entityManager($this->writer),
            $this->seed['target'],
            $this->seed['source'],
            function () use (&$set): void {
                $set = $this->startSet('album', $this->seed['target'], 'rating');
                $waiting = BlockedLockWait::await($this->observer, $set, $this->writerPid);
                self::assertStringStartsWith('INSERT INTO album_ratings', $this->statementOf($waiting['pid']));
            },
        );

        self::assertSame(['merged' => $this->seed['target']], $merged);
        self::assertNotNull($set);
        self::assertSame(['set' => true], $this->finish($set));
        self::assertSame(
            [[$this->seed['target'], 5]],
            $this->observer->fetchAllNumeric('SELECT album_id, rating FROM album_ratings WHERE user_id = ?', [$this->member]),
        );
    }

    /** @param 'love'|'rating' $mark */
    private function setWhileAMergeFoldsTheSong(string $mark): void
    {
        $playlist = AlbumMergeRace::playlist($this->observer, $this->member, [$this->seed['duplicate'] => 1]);
        $this->writer->beginTransaction();
        $this->writer->executeQuery('SELECT id FROM playlists WHERE id = ? FOR UPDATE', [$playlist])->free();

        $merge = AlbumMergeRace::start($this->schema, 'merge', ['target' => $this->seed['target'], 'source' => $this->seed['source']]);
        $this->children[] = $merge;
        $merging = BlockedLockWait::await($this->observer, $merge, $this->writerPid);
        self::assertStringContainsString('FROM playlists', $this->statementOf($merging['pid']), 'The merge holds the songs and waits at the playlist.');
        $set = $this->startSet('song', $this->seed['duplicate'], $mark);
        $waiting = BlockedLockWait::await($this->observer, $set, $merging['pid']);
        self::assertStringStartsWith('SELECT 1 FROM songs', $this->statementOf($waiting['pid']), 'The set waits for the merge at the song.');
        $this->writer->commit();

        self::assertSame(['merged' => $this->seed['target']], $this->finish($merge));
        self::assertSame(['notFound' => true], $this->finish($set));
    }

    /** The test session's set of the member's love of the song "Something", at FIRST_SET_AT. */
    private function firstSet(): void
    {
        MemberLoveRace::service(ArtistImportIdentityRace::entityManager($this->writer), new MockClock(new \DateTimeImmutable(self::FIRST_SET_AT)))
            ->set(Uuid::fromString($this->member), LoveKind::Song, LibraryReadScope::unrestricted(), PublicId::fromString($this->publicIdOf('song', $this->seed['moved'])), true);
    }

    /**
     * @param 'song'|'album'|'artist' $kind
     * @param 'love'|'rating'         $mark
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startSet(string $kind, string $item, string $mark = 'love'): array
    {
        $child = MemberLoveRace::startSet($this->schema, $this->member, $kind, $this->publicIdOf($kind, $item), $mark);
        $this->children[] = $child;

        return $child;
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed> what the child printed once it ended
     */
    private function finish(array $child): array
    {
        $this->children = array_values(array_filter($this->children, static fn (array $running): bool => $running['application'] !== $child['application']));

        return ArtistImportIdentityRace::finish($child, $this->observer);
    }

    /** @param 'song'|'album'|'artist' $kind */
    private function publicIdOf(string $kind, string $id): string
    {
        return (string) $this->observer->fetchOne(sprintf('SELECT public_id FROM %ss WHERE id = ?', $kind), [$id]);
    }

    /**
     * @param 'song'|'album' $kind
     *
     * @return list<array{string, string}> the item and time of each of the member's loves of the kind
     */
    private function loves(string $kind): array
    {
        $rows = $this->observer->fetchAllNumeric(
            $kind === 'song'
                ? 'SELECT song_id, loved_at FROM song_loves WHERE user_id = ? ORDER BY song_id'
                : 'SELECT album_id, loved_at FROM album_loves WHERE user_id = ? ORDER BY album_id',
            [$this->member],
        );

        return array_map(static fn (array $row): array => [(string) $row[0], (string) $row[1]], $rows);
    }

    /** The statement the backend runs or waits in. */
    private function statementOf(int $pid): string
    {
        $this->observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();

        return (string) $this->observer->fetchOne('SELECT query FROM pg_stat_activity WHERE pid = ?', [$pid]);
    }
}
