<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Command\RecordPartyHistoryCommand;
use App\Activity\Application\Command\RecordPlayCommand;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\ValueObject\RecommendationOrigin;
use App\Recommendation\Infrastructure\Doctrine\Repository\RecommendationRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Activity\PlayRace;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\HandChangeRace;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Fixtures\Catalog\RetagLockRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An album merge runs in one transaction. It locks both album rows in ID order, the source FOR
 * UPDATE and the target FOR NO KEY UPDATE, then the rows of every song the two albums hold, and
 * reads those songs only then. It therefore waits for a writer that holds one of them and merges
 * what that writer committed; a song stored for the source meanwhile waits and then fails instead of
 * being deleted with it; and a merge that fails before its commit leaves everything as it was. The
 * source's cover is discarded only after the commit. Each test holds one side open in the test
 * session while the other runs in a child process, waits until the child waits on a lock, then
 * commits. The tables copy the migrated ones without their PGroonga indexes or triggers; the
 * foreign keys of credits, of songs to their album and of playlist entries, lyrics and plays to
 * their song are added back.
 */
final class AlbumMergeRaceTest extends TestCase
{
    /** The SQLSTATE of a NOWAIT lock another session holds. */
    private const string LOCK_NOT_AVAILABLE = '55P03';

    /** The SQLSTATE of an insert whose foreign key names a row that does not exist. */
    private const string FOREIGN_KEY_VIOLATION = '23503';

    private Connection $writer;
    private Connection $observer;
    private string $schema;
    private string $tag;
    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->tag = random_bytes(4) |> bin2hex(...);
        $this->schema = 'album_merge_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // The reads after each lock see a competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        AlbumMergeRace::copyTables($this->observer);

        $this->writer = ArtistImportIdentityRace::connect($this->schema);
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

    /**
     * The merge fails in its transaction after it moved the songs, removed the duplicate, moved the
     * source's plays and loves, deleted the source and saved the target, before the commit. The
     * source keeps its songs, its cover, whose record and file are both still there, the love a
     * member holds of it and the plays of its song, and the target is as it was.
     */
    public function testAMergeThatFailsBeforeItsCommitLeavesTheAlbumsTheirSongsTheCoverLovesAndPlaysAsTheyWere(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $listener = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::love($this->observer, 'album', $listener, $seed['source']);
        $play = AlbumMergeRace::play($this->observer, $listener, $seed['moved'], $seed['source']);
        $failure = null;

        try {
            AlbumMergeRace::service(ArtistImportIdentityRace::entityManager($this->writer), static function (): never {
                throw new \RuntimeException('The merge failed before its commit.');
            })->mergeAlbums(Uuid::fromString($seed['target']), Uuid::fromString($seed['source']));
        } catch (\RuntimeException $caught) {
            $failure = $caught;
        }

        self::assertSame($seed['cover'], $this->observer->fetchOne('SELECT cover_image_id FROM albums WHERE id = ?', [$seed['source']]), 'The source keeps its cover.');
        self::assertSame(
            [$seed['kept'] => $seed['target'], $seed['moved'] => $seed['source'], $seed['duplicate'] => $seed['source']],
            $this->albumsOfSongs([$seed['kept'], $seed['moved'], $seed['duplicate']]),
        );
        self::assertSame(1, (int) $this->observer->fetchOne('SELECT count(*) FROM images WHERE id = ?', [$seed['cover']]), 'The cover\'s record is there.');
        self::assertFileExists($seed['coverFile'], 'The cover\'s file is there.');
        self::assertSame('[]', $this->observer->fetchOne('SELECT merged_from::text FROM albums WHERE id = ?', [$seed['target']]), 'The target records no merge.');
        self::assertSame([[$seed['source'], '2026-11-01 10:00:00.123456+00']], $this->lovesOf('album', $listener), 'The love still names the source.');
        self::assertSame($seed['source'], $this->observer->fetchOne('SELECT album_id FROM media_activities WHERE id = ?', [$play]), 'The plays still count for the source.');
        self::assertSame('The merge failed before its commit.', $failure?->getMessage());
    }

    /**
     * A member who loves the source loves the target while the merge runs, and has not committed
     * when the merge moves the loves. The merge's update of the source's loves waits for that love
     * on the primary key and fails once it commits; the merge moves them again from its savepoint,
     * now deleting the member's love of the source, and completes. The member holds the one love of
     * the target, at the time it was set.
     */
    public function testAMemberWhoLovesTheTargetWhileTheMergeMovesTheirLoveOfTheSourceEndsWithOneAndTheMergeCompletes(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::love($this->observer, 'album', $member, $seed['source']);
        $this->writer->beginTransaction();
        AlbumMergeRace::love($this->writer, 'album', $member, $seed['target'], '2026-11-15 12:00:00.5+00');

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = BlockedLockWait::await($this->observer, $merge, $this->writerPid());

        self::assertSame('transactionid', $waiting['waitsOn'], 'The merge waits for the love of the target to commit.');
        self::assertStringStartsWith('UPDATE album_loves SET album_id', $this->statementOf($waiting['pid']));
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([[$seed['target'], '2026-11-15 12:00:00.5+00']], $this->lovesOf('album', $member));
    }

    /** The same race for a rating: the member keeps the rating of the target, its time and no other. */
    public function testAMemberWhoRatesTheTargetWhileTheMergeMovesTheirRatingOfTheSourceKeepsTheNewRating(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::rate($this->observer, 'album', $member, $seed['source'], 5);
        $this->writer->beginTransaction();
        AlbumMergeRace::rate($this->writer, 'album', $member, $seed['target'], 2, '2026-12-15 12:00:00.5+00');

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = BlockedLockWait::await($this->observer, $merge, $this->writerPid());

        self::assertStringStartsWith('UPDATE album_ratings SET album_id', $this->statementOf($waiting['pid']));
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([[$seed['target'], 2, '2026-12-15 12:00:00.5+00']], $this->ratingsOf('album', $member));
    }

    /**
     * A merge moves the ratings of the source album and of its copy of the target's song. A member
     * who rated both sides keeps the rating of the side that survives.
     */
    public function testAMergeMovesTheRatingsOfTheSourceAndItsCopyAndKeepsThoseOfTheTarget(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        [$moving, $keeping] = [AlbumMergeRace::member($this->observer), AlbumMergeRace::member($this->observer)];
        foreach ([$moving, $keeping] as $member) {
            AlbumMergeRace::rate($this->observer, 'album', $member, $seed['source'], 5);
            AlbumMergeRace::rate($this->observer, 'song', $member, $seed['duplicate'], 5);
            AlbumMergeRace::rate($this->observer, 'song', $member, $seed['moved'], 1);
        }
        AlbumMergeRace::rate($this->observer, 'album', $keeping, $seed['target'], 2, '2026-11-01 10:00:00+00');
        AlbumMergeRace::rate($this->observer, 'song', $keeping, $seed['kept'], 3, '2026-11-01 10:00:00+00');

        self::assertSame(
            ['merged' => $seed['target']],
            AlbumMergeRace::merge(ArtistImportIdentityRace::entityManager($this->writer), $seed['target'], $seed['source']),
        );

        $time = '2026-12-01 10:00:00.123456+00';
        self::assertSame([[$seed['target'], 5, $time]], $this->ratingsOf('album', $moving));
        self::assertSame([[$seed['target'], 2, '2026-11-01 10:00:00+00']], $this->ratingsOf('album', $keeping));
        self::assertEqualsCanonicalizing([[$seed['kept'], 5, $time], [$seed['moved'], 1, $time]], $this->ratingsOf('song', $moving));
        self::assertEqualsCanonicalizing([[$seed['kept'], 3, '2026-11-01 10:00:00+00'], [$seed['moved'], 1, $time]], $this->ratingsOf('song', $keeping));
    }

    /**
     * A merge moves the recommendations from and to the source album and its copy of the target's song.
     * One that the target or the kept song already has, or that would name an item twice, is dropped.
     */
    public function testAMergeMovesTheRecommendationsOfTheSourceAndItsCopy(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        $recommend = function (string $sourceType, string $source, string $targetType, string $target) use ($member): string {
            $id = (new Uuid())->toString();
            $this->observer->executeStatement(
                "INSERT INTO recommendations (id, public_id, user_id, name, source_type, source_id, target_type, target_id, score, origin, created_at, updated_at) VALUES (?, ?, ?, 'default', ?, ?, ?, ?, 0.5, 'member', now(), now())",
                [$id, (new PublicId())->toString(), $member, $sourceType, $source, $targetType, $target],
            );

            return $id;
        };
        $fromAlbum = $recommend('album', $seed['source'], 'song', $seed['moved']);
        $toAlbum = $recommend('song', $seed['moved'], 'album', $seed['source']);
        $fromCopy = $recommend('song', $seed['duplicate'], 'song', $seed['moved']);
        $toCopy = $recommend('album', $seed['target'], 'song', $seed['duplicate']);
        $kept = $recommend('song', $seed['moved'], 'song', $seed['kept']);
        $recommend('song', $seed['moved'], 'song', $seed['duplicate']);
        $recommend('song', $seed['duplicate'], 'song', $seed['kept']);
        $recommend('album', $seed['target'], 'album', $seed['source']);

        self::assertSame(
            ['merged' => $seed['target']],
            AlbumMergeRace::merge(ArtistImportIdentityRace::entityManager($this->writer), $seed['target'], $seed['source']),
        );

        $stored = [];
        foreach ($this->observer->fetchAllNumeric('SELECT id::text, source_id, target_id FROM recommendations') as [$id, $source, $target]) {
            $stored[$id] = [$source, $target];
        }
        self::assertEqualsCanonicalizing([$fromAlbum, $toAlbum, $fromCopy, $toCopy, $kept], array_keys($stored));
        self::assertSame([$seed['target'], $seed['moved']], $stored[$fromAlbum]);
        self::assertSame([$seed['moved'], $seed['target']], $stored[$toAlbum]);
        self::assertSame([$seed['kept'], $seed['moved']], $stored[$fromCopy]);
        self::assertSame([$seed['target'], $seed['kept']], $stored[$toCopy]);
        self::assertSame([$seed['moved'], $seed['kept']], $stored[$kept]);
    }

    /**
     * An account deletion meets a merge that has moved the member's loves of the source album and
     * of the source's copy of a song and not committed. The moves only updated the loves' items, so
     * the merge holds no lock on the member's row, which another session can lock for update. The
     * deletion takes that row and waits for the merge at the moved loves its cascade deletes; once
     * the merge commits, it deletes them and both have completed.
     */
    public function testAnAccountDeletionWaitsForAMergeThatMovedTheMembersLovesAndBothComplete(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::love($this->observer, 'album', $member, $seed['source']);
        AlbumMergeRace::love($this->observer, 'song', $member, $seed['duplicate']);
        $merger = $this->writerPid();
        $deletion = null;

        $merged = AlbumMergeRace::merge(
            ArtistImportIdentityRace::entityManager($this->writer),
            $seed['target'],
            $seed['source'],
            function () use (&$deletion, $member, $merger): void {
                self::assertFalse($this->isLocked('users', $member, 'FOR UPDATE'), 'The merge holds no lock on the member\'s row.');
                $deletion = $this->startChild('delete-member', ['member' => $member]);
                $waiting = BlockedLockWait::await($this->observer, $deletion, $merger);
                self::assertSame('transactionid', $waiting['waitsOn'], 'The deletion waits for the merge to commit.');
            },
        );

        self::assertSame(['merged' => $seed['target']], $merged);
        self::assertNotNull($deletion);
        self::assertSame(['deleted' => 1], $this->finish($deletion));
        self::assertSame([], $this->lovesOf('album', $member));
        self::assertSame([], $this->lovesOf('song', $member));
    }

    /**
     * The merge fails in its transaction after it folded the source's copy of the target's song into
     * that song and removed the copy, before the commit. The copy is still there, and with it the
     * entry a member's playlist holds of it beside the target's song, its lyrics, the member's plays
     * of it and the member's love of it; the playlist, the target song's plays and the loves are as
     * they were.
     */
    public function testAMergeThatFailsBeforeItsCommitLeavesWhatUsersHoldOnTheCopyWithIt(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $listener = AlbumMergeRace::member($this->observer);
        $playlist = AlbumMergeRace::playlist($this->observer, $listener, [$seed['duplicate'] => 0, $seed['kept'] => 1]);
        AlbumMergeRace::lyrics($this->observer, $seed['duplicate'], 'Here come old flat-top');
        AlbumMergeRace::play($this->observer, $listener, $seed['duplicate'], $seed['source']);
        AlbumMergeRace::play($this->observer, $listener, $seed['kept'], $seed['target'], count: 2);
        AlbumMergeRace::love($this->observer, 'song', $listener, $seed['duplicate']);
        $before = $this->holdingsOf($listener, $playlist, $seed['duplicate'], $seed['kept']);
        $failure = null;

        try {
            AlbumMergeRace::service(ArtistImportIdentityRace::entityManager($this->writer), static function (): never {
                throw new \RuntimeException('The merge failed before its commit.');
            })->mergeAlbums(Uuid::fromString($seed['target']), Uuid::fromString($seed['source']));
        } catch (\RuntimeException $caught) {
            $failure = $caught;
        }

        self::assertSame('The merge failed before its commit.', $failure?->getMessage());
        self::assertSame([$seed['duplicate'] => $seed['source']], $this->albumsOfSongs([$seed['duplicate']]), 'The copy is still there.');
        self::assertSame($before, $this->holdingsOf($listener, $playlist, $seed['duplicate'], $seed['kept']));
    }

    /**
     * A save of a playlist that holds the source's copy of the target's song holds the playlist's
     * row and its entries, as every save does, and has moved the copy's entry to position 4 when
     * the merge comes to lock the playlist. The merge waits in that lock. Once the save committed,
     * it folds the entries the save left: the playlist holds the target's song at position 4, and
     * its version counts the save and the merge.
     */
    public function testAPlaylistSaveInFlightWhenTheMergeReachesThePlaylistCompletesFirstAndTheFoldActsOnWhatItLeft(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $playlist = AlbumMergeRace::playlist($this->observer, (new Uuid())->toString(), [$seed['duplicate'] => 0, $seed['moved'] => 1]);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('UPDATE playlists SET persistence_version = persistence_version + 1 WHERE id = ? AND persistence_version = 0', [$playlist]);
        $this->writer->executeQuery('SELECT song_id FROM playlist_song WHERE playlist_id = ? ORDER BY position, song_id FOR UPDATE', [$playlist])->free();
        $this->writer->executeStatement('UPDATE playlist_song SET position = 4 WHERE playlist_id = ? AND song_id = ?', [$playlist, $seed['duplicate']]);

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = RetagLockRace::awaitLockWait($this->observer, $merge);

        self::assertStringContainsString('FROM playlists', $this->statementOf($waiting['pid']), 'The merge waits to lock the playlist.');
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([$seed['moved'] => 1, $seed['kept'] => 4], $this->entriesOf($playlist));
        self::assertSame(2, (int) $this->observer->fetchOne('SELECT persistence_version FROM playlists WHERE id = ?', [$playlist]));
    }

    /**
     * A fetch stores lyrics for the target's song, which had none, and has not committed when the
     * merge moves the lyrics of the source's copy to that song. The merge waits for the fetch, and
     * once it committed leaves the song the fetched lyrics as its one lyrics row and completes,
     * rather than failing on the key that allows a song one lyrics row.
     */
    public function testAFetchThatStoresLyricsForTheKeptSongWhileTheMergeMovesTheCopysLeavesItOneRowAndTheMergeCompletes(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        AlbumMergeRace::lyrics($this->observer, $seed['duplicate'], 'Here come old flat-top');
        $this->writer->beginTransaction();
        $fetched = AlbumMergeRace::lyrics($this->writer, $seed['kept'], 'Come together, right now');

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = RetagLockRace::awaitLockWait($this->observer, $merge);

        self::assertSame('transactionid', $waiting['waitsOn'], 'The merge waits for the fetch to commit.');
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(
            [[$fetched, $seed['kept'], 'Come together, right now']],
            $this->observer->fetchAllNumeric('SELECT id, song_id, plain_lyrics FROM lyrics ORDER BY id'),
        );
    }

    /**
     * A play of the target's song is being recorded, which holds the user's play row of it, when
     * the merge locks the user's plays of the source's copy and of that song. The merge waits for
     * it, and once it committed counts it: the user's one play row of the song adds the copy's three
     * plays to the song's two and the one just recorded, with the time, platform and player of that
     * last one.
     */
    public function testAPlayOfTheKeptSongThatCommitsWhileTheMergeWaitsForItsPlayRowIsCounted(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $listener = (new Uuid())->toString();
        AlbumMergeRace::play($this->observer, $listener, $seed['duplicate'], $seed['source'], count: 3);
        $keptPlay = AlbumMergeRace::play($this->observer, $listener, $seed['kept'], $seed['target'], count: 2, lastPlayedAt: '2026-11-01 08:00:00+00');
        $this->writer->beginTransaction();
        $this->writer->executeStatement(
            "UPDATE media_activities SET play_count = play_count + 1, last_played_at = '2026-11-15 12:00:00.5+00', last_platform = 'ios', last_player = 'Baander' WHERE id = ?",
            [$keptPlay],
        );

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = RetagLockRace::awaitLockWait($this->observer, $merge);

        self::assertStringContainsString('FROM media_activities', $this->statementOf($waiting['pid']), 'The merge waits to lock the plays.');
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(
            [[$keptPlay, $seed['kept'], 6, '2026-11-15 12:00:00.5+00', 'ios', 'Baander']],
            array_map(
                static fn (array $row): array => [(string) $row[0], (string) $row[1], (int) $row[2], (string) $row[3], (string) $row[4], (string) $row[5]],
                $this->observer->fetchAllNumeric('SELECT id, song_id, play_count, last_played_at, last_platform, last_player FROM media_activities WHERE user_id = ?', [$listener]),
            ),
        );
    }

    /**
     * A listener of the source's copy plays the target's song for the first time while the merge
     * runs. The merge's update, which points the copy's row at that song, waits for the play on the
     * unique index and fails once it commits; the fold runs again from its savepoint and adds the
     * copy's plays to the row the play stored.
     */
    public function testAFirstPlayOfTheKeptSongThatCommitsWhileTheMergeMovesTheCopysPlaysIsAddedToThem(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::play($this->observer, $member, $seed['duplicate'], $seed['source'], count: 3);
        $this->writer->beginTransaction();
        self::assertSame(1, $this->record($member, $seed['kept']));

        $merge = $this->mergeThatWaitsToMoveThePlays($seed);
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([[$seed['kept'], 4]], $this->playsOf($member));
    }

    public function testTheCopysPlaysMoveWhenTheFirstPlayOfTheKeptSongThatTheMergeWaitedForRollsBack(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::play($this->observer, $member, $seed['duplicate'], $seed['source'], count: 3);
        $this->writer->beginTransaction();
        self::assertSame(1, $this->record($member, $seed['kept']));

        $merge = $this->mergeThatWaitsToMoveThePlays($seed);
        $this->writer->rollBack();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([[$seed['kept'], 3]], $this->playsOf($member));
    }

    /**
     * The merge has folded one duplicate and waits with the next when a member plays the folded one
     * for the first time. The play waits for the merge, which holds the song FOR UPDATE since before
     * it read the plays, and is refused once the merge deleted the song. Stored beside the merge,
     * the play would keep no song.
     */
    public function testAFirstPlayOfACopyTheMergeHasFoldedWaitsForTheMergeAndIsRefused(): void
    {
        [$seed, $folded, $merge, $mergePid] = $this->mergeHeldAfterItsFirstFold();
        $member = AlbumMergeRace::member($this->observer);

        $play = $this->startPlay($member, $folded);
        BlockedLockWait::await($this->observer, $play, $mergePid);
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(['notFound' => true], $this->finish($play));
        self::assertSame([], $this->playsOf($member));
    }

    public function testALaterPlayOfACopyTheMergeHasFoldedIsRefusedAndOneOfTheKeptSongAddsToTheSum(): void
    {
        $listener = AlbumMergeRace::member($this->observer);
        $other = AlbumMergeRace::member($this->observer);
        [$seed, $folded, $merge, $mergePid] = $this->mergeHeldAfterItsFirstFold(function (string $kept, string $duplicate) use ($listener, $other): void {
            foreach ([$listener, $other] as $member) {
                AlbumMergeRace::play($this->observer, $member, $duplicate, $this->albumOf($duplicate), count: 3);
                AlbumMergeRace::play($this->observer, $member, $kept, $this->albumOf($kept), count: 2);
            }
        });
        $kept = $this->observer->fetchOne('SELECT kept.id FROM songs kept JOIN songs copy ON copy.hash = kept.hash AND copy.id <> kept.id WHERE copy.id = ?', [$folded]);

        $ofTheCopy = $this->startPlay($listener, $folded);
        BlockedLockWait::await($this->observer, $ofTheCopy, $mergePid);
        $ofTheKept = $this->startPlay($other, $kept);
        BlockedLockWait::await($this->observer, $ofTheKept, $mergePid);
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(['notFound' => true], $this->finish($ofTheCopy));
        self::assertSame(['plays' => 6], $this->finish($ofTheKept));
        self::assertSame([[$kept, 5]], $this->playsOf($listener));
        self::assertSame([[$kept, 6]], $this->playsOf($other));
    }

    /**
     * An app names the copy's album with the play. The merge holds that album and waits for a
     * playlist, before it locks the copy for its removal, when the play is stored. The play waits
     * for the album and holds nothing the merge needs. The table's foreign key to the song is the
     * older one here, so PostgreSQL checks it before the one to the album.
     */
    public function testAFirstPlayOfACopyThatNamesItsAlbumWaitsForTheMergeWithoutHoldingTheCopy(): void
    {
        $this->observer->executeStatement('ALTER TABLE media_activities ADD CONSTRAINT fk_media_activities_album_id FOREIGN KEY (album_id) REFERENCES albums (id) ON DELETE SET NULL');
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        $playlist = AlbumMergeRace::playlist($this->observer, (new Uuid())->toString(), [$seed['duplicate'] => 0]);
        $this->writer->beginTransaction();
        $this->writer->executeQuery('SELECT id FROM playlists WHERE id = ? FOR UPDATE', [$playlist])->free();
        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $mergePid = BlockedLockWait::await($this->observer, $merge, $this->writerPid())['pid'];

        $play = $this->startPlay($member, $seed['duplicate'], $seed['source']);
        BlockedLockWait::await($this->observer, $play, $mergePid);
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(['notFound' => true], $this->finish($play));
        self::assertSame([], $this->playsOf($member));
    }

    /**
     * A party records the source's copy for two followers in one transaction: it has locked and
     * raised the row of the one who played the copy before when the merge comes to lock the plays,
     * and then stores the first play of the other. The merge holds the song in a mode that insert
     * passes, so both complete, and both plays count on the target's song.
     */
    public function testAPartysPlaysOfTheCopyByAFollowerWithARowAndOneWithoutAreBothFolded(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $listener = AlbumMergeRace::member($this->observer);
        $newcomer = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::play($this->observer, $listener, $seed['duplicate'], $seed['source'], count: 3);
        $this->writer->beginTransaction();
        self::assertSame(4, $this->record($listener, $seed['duplicate']));

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        BlockedLockWait::await($this->observer, $merge, $this->writerPid());
        self::assertSame(1, $this->record($newcomer, $seed['duplicate']));
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([[$seed['kept'], 4]], $this->playsOf($listener));
        self::assertSame([[$seed['kept'], 1]], $this->playsOf($newcomer));
    }

    /**
     * A party records the source's copy for two followers who both have a row of it, the one with
     * the higher row ID first, and the merge starts after that first play. The party has locked
     * both rows by then, so the merge waits with none of them held. Locked one play at a time, the
     * second row would be the merge's while the merge waits for the first.
     */
    public function testAPartyThatReachesItsFollowersRowsAgainstTheMergesOrderCompletesAndSoDoesTheMerge(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $rows = [];
        foreach ([AlbumMergeRace::member($this->observer), AlbumMergeRace::member($this->observer)] as $member) {
            $rows[AlbumMergeRace::play($this->observer, $member, $seed['duplicate'], $seed['source'], count: 3)] = $member;
        }
        krsort($rows);
        $manager = ArtistImportIdentityRace::entityManager($this->writer);
        $merge = null;
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RecordPlayCommand $play) use ($manager, $seed, &$merge): Envelope {
            PlayRace::handler($manager)($play);
            if ($merge === null) {
                $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
                BlockedLockWait::await($this->observer, $merge, $this->writerPid());
            }

            return new Envelope($play);
        });

        PlayRace::partyHandler($manager, $bus, $this->createStub(...))(new RecordPartyHistoryCommand(
            array_map(Uuid::fromString(...), array_values($rows)),
            null,
            Uuid::fromString($seed['duplicate']),
            new \DateTimeImmutable(),
        ));

        self::assertNotNull($merge);
        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        foreach ($rows as $member) {
            self::assertSame([[$seed['kept'], 4]], $this->playsOf($member));
        }
    }

    /**
     * A save holds a playlist with one duplicate when the merge comes to lock the playlists, and
     * then adds another duplicate, whose key it takes FOR KEY SHARE. The merge holds that song FOR
     * NO KEY UPDATE until it has the playlists, so the save completes and the merge folds both.
     */
    public function testAPlaylistSaveThatAddsASecondCopyWhileTheMergeWaitsForThePlaylistCompletes(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        [$otherKept, $otherCopy] = $this->anotherCopy($seed);
        $playlist = AlbumMergeRace::playlist($this->observer, (new Uuid())->toString(), [$seed['duplicate'] => 0]);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('UPDATE playlists SET persistence_version = persistence_version + 1 WHERE id = ? AND persistence_version = 0', [$playlist]);

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        BlockedLockWait::await($this->observer, $merge, $this->writerPid());
        $this->writer->executeStatement(
            'INSERT INTO playlist_song (id, playlist_id, song_id, position, created_at, updated_at) VALUES (?, ?, ?, 1, now(), now())',
            [(new Uuid())->toString(), $playlist, $otherCopy],
        );
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([$seed['kept'] => 0, $otherKept => 1], $this->entriesOf($playlist));
    }

    /**
     * A member who loves the source's copy of the target's song loves that song while the merge
     * runs, and has not committed when the fold moves the love of the copy. The fold's update waits
     * for that love on the primary key and fails once it commits; the fold moves the copy's loves
     * again from its savepoint, now deleting the member's love of the copy, and the merge completes.
     * The member holds the one love of the song, at the time it was set.
     */
    public function testAMemberWhoLovesTheKeptSongWhileTheMergeMovesTheirLoveOfTheCopyEndsWithOneAndTheMergeCompletes(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        AlbumMergeRace::love($this->observer, 'song', $member, $seed['duplicate']);
        $this->writer->beginTransaction();
        AlbumMergeRace::love($this->writer, 'song', $member, $seed['kept'], '2026-11-15 12:00:00.5+00');

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = BlockedLockWait::await($this->observer, $merge, $this->writerPid());

        self::assertSame('transactionid', $waiting['waitsOn'], 'The merge waits for the love of the kept song to commit.');
        self::assertStringStartsWith('UPDATE song_loves SET song_id', $this->statementOf($waiting['pid']));
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame([[$seed['kept'], '2026-11-15 12:00:00.5+00']], $this->lovesOf('song', $member));
    }

    /**
     * A member recommends the source's copy of a song and has not committed when the merge reaches it. The
     * merge waits before it removes the copy, then finds the recommendation and names the kept song in it.
     */
    public function testARecommendationOfTheCopyThatAMemberIsStoringNamesTheKeptSongAfterTheMerge(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = AlbumMergeRace::member($this->observer);
        $recommendation = Recommendation::create('song', $seed['duplicate'], 'song', $seed['moved'], 0.5, Uuid::fromString($member), origin: RecommendationOrigin::Member);
        $recommendations = new RecommendationRepository(ArtistImportIdentityRace::entityManager($this->writer));

        $this->writer->beginTransaction();
        $recommendations->lockMemberRecommendations(Uuid::fromString($member));
        self::assertTrue($recommendations->holdItems($recommendation));
        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        BlockedLockWait::await($this->observer, $merge, $this->writerPid());
        self::assertTrue($recommendations->insertUnlessStored($recommendation));
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(
            [[$recommendation->getId()->toString(), $seed['kept'], $seed['moved']]],
            $this->observer->fetchAllNumeric('SELECT id::text, source_id, target_id FROM recommendations'),
        );
    }

    /**
     * A member's play of a source song names an artist that holds no credit. The test holds an
     * earlier play of the source, so the merge, holding both albums and their songs, waits to lock
     * the source's plays. A hand change then credits that artist on a source song: it takes the
     * artist's row and waits for the song's. Once the test commits, the merge locks the artist's
     * play, which the hand change has not taken, and commits; the hand change then credits the
     * artist on the moved song. A hand change that locked the artist's plays with its row would
     * hold that play while it waited for the song, and the merge would wait for it in turn.
     */
    public function testACreditOfAnArtistWithoutCreditsAddedWhileTheMergeHoldsTheSongsWaitsAndBothComplete(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $artist = MatchApplyRace::insertArtist($this->observer, 'Ringo Starr ' . $this->tag);
        $plays = [
            AlbumMergeRace::play($this->observer, AlbumMergeRace::member($this->observer), $seed['moved'], $seed['source']),
            AlbumMergeRace::play($this->observer, AlbumMergeRace::member($this->observer), $seed['moved'], $seed['source']),
        ];
        // The merge locks the source's plays in ID order: it reaches the held one first.
        usort($plays, static fn (string $one, string $other): int => strcmp(Uuid::fromString($one)->toBinary(), Uuid::fromString($other)->toBinary()));
        [$held, $artistsPlay] = $plays;
        $this->observer->executeStatement('UPDATE media_activities SET artist_id = ? WHERE id = ?', [$artist, $artistsPlay]);
        $this->writer->beginTransaction();
        $this->writer->executeQuery('SELECT id FROM media_activities WHERE id = ? FOR UPDATE', [$held])->free();

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $merging = BlockedLockWait::await($this->observer, $merge, $this->writerPid());
        self::assertStringStartsWith('SELECT activity.id FROM media_activities activity', $this->statementOf($merging['pid']), 'The merge holds the songs and waits to lock the source\'s plays.');
        $credit = HandChangeRace::start($this->schema, 'add', [
            'artist' => $this->publicIdOf('artists', $artist),
            'target' => 'song',
            'targetId' => $this->publicIdOf('songs', $seed['moved']),
            'role' => 'producer',
        ]);
        $this->children[] = $credit;
        $crediting = BlockedLockWait::await($this->observer, $credit, $merging['pid']);
        self::assertStringContainsString('FROM songs', $this->statementOf($crediting['pid']), 'The hand change holds the artist and waits for the song.');
        $this->writer->commit();

        self::assertSame(
            ['merge' => ['merged' => $seed['target']], 'credit' => ['outcome' => 'changed']],
            ['merge' => $this->finish($merge), 'credit' => $this->finish($credit)],
        );
        self::assertSame(
            ['the artist\'s play' => $seed['target'], 'the artist\'s credits on the moved song' => 1],
            [
                'the artist\'s play' => (string) $this->observer->fetchOne('SELECT album_id FROM media_activities WHERE id = ?', [$artistsPlay]),
                'the artist\'s credits on the moved song' => (int) $this->observer->fetchOne('SELECT count(*) FROM artist_song WHERE artist_id = ? AND song_id = ?', [$artist, $seed['moved']]),
            ],
        );
    }

    /**
     * The test holds a source song's row. The merge waits for it, and by then holds both album
     * rows: the source so that nothing may refer to it anew, the target only against other writers
     * of it. Once the test commits a new title, the merge moves the song with that title, deletes
     * the source and then discards the source's cover.
     */
    public function testAMergeWaitsForASourceSongsRowHoldingBothAlbumRowsAndMovesTheSongAsCommitted(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $this->holdSong($seed['moved']);

        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = RetagLockRace::awaitLockWait($this->observer, $merge);

        self::assertNotSame('advisory', $waiting['waitsOn'], 'The merge waits for the song\'s row.');
        self::assertTrue($this->isLocked('albums', $seed['source'], 'FOR KEY SHARE'), 'It holds the source against anything referring to it.');
        self::assertTrue($this->isLocked('albums', $seed['target'], 'FOR NO KEY UPDATE'), 'It holds the target against its other writers.');
        self::assertFalse($this->isLocked('albums', $seed['target'], 'FOR KEY SHARE'), 'A song may still be stored for the target.');
        $this->writer->executeStatement("UPDATE songs SET title = 'Something (2019 Mix)' WHERE id = ?", [$seed['moved']]);
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(
            ['album_id' => $seed['target'], 'title' => 'Something (2019 Mix)'],
            $this->observer->fetchAssociative('SELECT album_id, title FROM songs WHERE id = ?', [$seed['moved']]),
        );
        self::assertSame([$seed['kept'] => $seed['target'], $seed['moved'] => $seed['target']], $this->albumsOfSongs([$seed['kept'], $seed['moved'], $seed['duplicate']]));
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM albums WHERE id = ?', [$seed['source']]));
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM images WHERE id = ?', [$seed['cover']]), 'The cover\'s record is discarded after the commit.');
        self::assertFileDoesNotExist($seed['coverFile'], 'So is its file.');
    }

    /**
     * While the merge holds its locks and waits for a song the test holds, an import stores a song
     * for the source and another for the target. The first waits for the source's row and fails on
     * its foreign key once the merge deleted the source, rather than being deleted with it unseen;
     * the second is stored at once and stays on the target.
     */
    public function testASongStoredForTheSourceDuringTheMergeWaitsAndFailsWhileOneForTheTargetIsStoredAtOnce(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $this->holdSong($seed['moved']);
        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        RetagLockRace::awaitLockWait($this->observer, $merge);

        $intoSource = $this->startChild('insert', ['album' => $seed['source']]);
        RetagLockRace::awaitLockWait($this->observer, $intoSource);
        $intoTarget = $this->finish($this->startChild('insert', ['album' => $seed['target']]));
        $this->writer->commit();

        self::assertSame(['merged' => $seed['target']], $this->finish($merge));
        self::assertSame(['sqlstate' => self::FOREIGN_KEY_VIOLATION], $this->finish($intoSource), 'The song stored for the source waited and then failed.');
        self::assertArrayHasKey('inserted', $intoTarget, 'The song stored for the target did not wait for the merge.');
        self::assertSame([$intoTarget['inserted'] => $seed['target']], $this->albumsOfSongs([(string) $intoTarget['inserted']]));
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM albums WHERE id = ?', [$seed['source']]));
    }

    /**
     * The admin's lookup loaded the target before another session matched it to a release, gave
     * it a label and committed. The merge reads the target again under its lock: it keeps the
     * release and the label, rather than filling the label from the source as the target it
     * looked up, which had none, would.
     */
    public function testATargetChangedAfterTheLookupBeforeTheMergeKeepsWhatWasCommitted(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $this->observer->executeStatement("UPDATE albums SET label = 'Apple' WHERE id = ?", [$seed['source']]);
        $manager = ArtistImportIdentityRace::entityManager($this->writer);
        self::assertNull(MatchApplyRace::services($manager, null)['albums']->findByUuid(Uuid::fromString($seed['target']))?->getLabel());
        $this->observer->executeStatement(
            "UPDATE albums SET release_mbid = ?, matched_at = now(), label = 'Parlophone' WHERE id = ?",
            [MatchApplyRace::RELEASE_ID, $seed['target']],
        );

        self::assertSame(['merged' => $seed['target']], AlbumMergeRace::merge($manager, $seed['target'], $seed['source']));

        self::assertSame(
            ['release_mbid' => MatchApplyRace::RELEASE_ID, 'label' => 'Parlophone'],
            $this->observer->fetchAssociative('SELECT release_mbid, label FROM albums WHERE id = ?', [$seed['target']]),
        );
    }

    /**
     * Two admins merge the same source at once, into two targets. The second merge waits for the
     * first one's locks; once that one committed, the source is gone and the second answers "not
     * found" without changing its target.
     */
    public function testTwoMergesOfOneSourceAtOnceMergeItOnceAndTheOtherIsNotFound(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $otherTarget = AlbumMergeRace::insertAlbum($this->observer, $seed['library'], 'Abbey Road (Deluxe)');
        $otherSong = AlbumMergeRace::insertSong($this->observer, $otherTarget, 'Golden Slumbers', 'golden-slumbers-' . $this->tag);
        $second = null;

        $first = AlbumMergeRace::merge(ArtistImportIdentityRace::entityManager($this->writer), $seed['target'], $seed['source'], function () use ($seed, $otherTarget, &$second): void {
            $second = $this->startChild('merge', ['target' => $otherTarget, 'source' => $seed['source']]);
            RetagLockRace::awaitLockWait($this->observer, $second);
        });

        self::assertSame(['merged' => $seed['target']], $first);
        self::assertNotNull($second);
        self::assertSame(['notFound' => 'Source album not found.'], $this->finish($second));
        self::assertSame([$seed['moved'] => $seed['target'], $otherSong => $otherTarget], $this->albumsOfSongs([$seed['moved'], $otherSong]));
        self::assertSame('[]', $this->observer->fetchOne('SELECT merged_from::text FROM albums WHERE id = ?', [$otherTarget]), 'The other target records no merge.');
    }

    /**
     * Starts the merge while the test session holds an uncommitted first play of the kept song, and
     * returns it once it waits for that play to move the copy's row there.
     *
     * @param array{target: string, source: string} $seed
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function mergeThatWaitsToMoveThePlays(array $seed): array
    {
        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = BlockedLockWait::await($this->observer, $merge, $this->writerPid());
        self::assertStringContainsString('UPDATE media_activities', $this->statementOf($waiting['pid']), 'The merge waits to move the plays.');

        return $merge;
    }

    /**
     * Starts a merge of an album with two duplicates that has folded the first and waits for the
     * lyrics of the second, which the test session holds until its transaction ends.
     *
     * @param ?\Closure(string, string): void $before runs with the first kept song and its duplicate before the merge starts
     *
     * @return array{array<string, string>, string, array{process: resource, output: resource, application: string}, int} the
     *         seed, the folded duplicate, the merge and its backend process ID
     */
    private function mergeHeldAfterItsFirstFold(?\Closure $before = null): array
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $folds = [[$seed['kept'], $seed['duplicate']], $this->anotherCopy($seed)];
        // The merge folds the duplicates in ID order.
        usort($folds, static fn (array $one, array $other): int => strcmp($one[1], $other[1]));
        [[$kept, $folded], [, $next]] = $folds;
        if ($before !== null) {
            $before($kept, $folded);
        }
        AlbumMergeRace::lyrics($this->observer, $next, 'Here come old flat top');
        $this->writer->beginTransaction();
        $this->writer->executeQuery('SELECT id FROM lyrics WHERE song_id = ? FOR UPDATE', [$next])->free();
        $merge = $this->startChild('merge', ['target' => $seed['target'], 'source' => $seed['source']]);
        $waiting = BlockedLockWait::await($this->observer, $merge, $this->writerPid());
        self::assertStringContainsString('DELETE FROM lyrics', $this->statementOf($waiting['pid']), 'The merge waits with its second fold.');

        return [$seed, $folded, $merge, $waiting['pid']];
    }

    /**
     * Stores another song of the target and a copy of it from the same file in the source.
     *
     * @param array{target: string, source: string} $seed
     *
     * @return array{string, string} the target's song and its copy
     */
    private function anotherCopy(array $seed): array
    {
        return [
            AlbumMergeRace::insertSong($this->observer, $seed['target'], 'Octopus\'s Garden', 'octopus-' . $this->tag),
            AlbumMergeRace::insertSong($this->observer, $seed['source'], 'Octopus\'s Garden', 'octopus-' . $this->tag),
        ];
    }

    private function albumOf(string $song): string
    {
        return $this->albumsOfSongs([$song])[$song];
    }

    /** Records a play in the test session's transaction, as the player does. */
    private function record(string $member, string $song): int
    {
        return PlayRace::record(ArtistImportIdentityRace::entityManager($this->writer), ['member' => $member, 'song' => $song]);
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function startPlay(string $member, string $song, ?string $album = null): array
    {
        $child = PlayRace::start($this->schema, array_filter(['member' => $member, 'song' => $song, 'album' => $album]));
        $this->children[] = $child;

        return $child;
    }

    /** @return list<array{?string, int}> the song and count of each of the member's play rows */
    private function playsOf(string $member): array
    {
        return array_map(
            static fn (array $row): array => [$row[0] === null ? null : (string) $row[0], (int) $row[1]],
            $this->observer->fetchAllNumeric('SELECT song_id, play_count FROM media_activities WHERE user_id = ? ORDER BY created_at, id', [$member]),
        );
    }

    /** Opens a transaction in the test session that holds the song's row as a writer of it does. */
    private function holdSong(string $songId): void
    {
        $this->writer->beginTransaction();
        $this->writer->executeQuery('SELECT id FROM songs WHERE id = ? FOR NO KEY UPDATE', [$songId])->free();
    }

    /**
     * @param 'merge'|'insert'|'delete-member' $mode
     * @param array<string, mixed>             $payload
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startChild(string $mode, array $payload): array
    {
        $child = AlbumMergeRace::start($this->schema, $mode, $payload);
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

    /**
     * @param list<string> $songIds
     *
     * @return array<string, string> the album of each song that still exists, by song ID in the order given
     */
    private function albumsOfSongs(array $songIds): array
    {
        $albums = [];
        foreach ($songIds as $songId) {
            $album = $this->observer->fetchOne('SELECT album_id FROM songs WHERE id = ?', [$songId]);
            if ($album !== false) {
                $albums[$songId] = (string) $album;
            }
        }

        return $albums;
    }

    private function publicIdOf(string $table, string $id): string
    {
        return (string) $this->observer->fetchOne(sprintf('SELECT public_id FROM %s WHERE id = ?', $table), [$id]);
    }

    /** The statement the session with this process ID runs. */
    private function statementOf(int $pid): string
    {
        return (string) $this->observer->fetchOne('SELECT query FROM pg_stat_activity WHERE pid = ?', [$pid]);
    }

    /** @return array<string, int> the position of each song the playlist holds, by song ID */
    private function entriesOf(string $playlistId): array
    {
        $entries = [];
        foreach ($this->observer->fetchAllNumeric('SELECT song_id, position FROM playlist_song WHERE playlist_id = ? ORDER BY position', [$playlistId]) as [$song, $position]) {
            $entries[(string) $song] = (int) $position;
        }

        return $entries;
    }

    /**
     * @return array<string, mixed> the playlist's version and entries, the lyrics and the member's plays and loves of both
     *                              songs, as PostgreSQL holds them
     */
    private function holdingsOf(string $userId, string $playlistId, string ...$songIds): array
    {
        return [
            'version' => (int) $this->observer->fetchOne('SELECT persistence_version FROM playlists WHERE id = ?', [$playlistId]),
            'entries' => $this->entriesOf($playlistId),
            'lyrics' => $this->observer->fetchAllNumeric('SELECT id, song_id, plain_lyrics FROM lyrics ORDER BY id'),
            'plays' => $this->observer->fetchAllNumeric('SELECT id, song_id, album_id, play_count FROM media_activities WHERE user_id = ? ORDER BY id', [$userId]),
            'loves' => $this->observer->fetchAllNumeric(
                'SELECT song_id, loved_at FROM song_loves WHERE user_id = ? AND song_id IN (?, ?) ORDER BY song_id',
                [$userId, ...$songIds],
            ),
        ];
    }

    private function writerPid(): int
    {
        return (int) $this->writer->fetchOne('SELECT pg_backend_pid()');
    }

    /**
     * @param 'album'|'song' $kind
     *
     * @return list<array{string, string}> the item and time of each of the member's loves of the kind
     */
    private function lovesOf(string $kind, string $member): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], (string) $row[1]],
            $this->observer->fetchAllNumeric("SELECT {$kind}_id, loved_at FROM {$kind}_loves WHERE user_id = ? ORDER BY {$kind}_id", [$member]),
        );
    }

    /**
     * @param 'album'|'song' $kind
     *
     * @return list<array{string, int, string}> the item, rating and time of each of the member's ratings of the kind
     */
    private function ratingsOf(string $kind, string $member): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], (int) $row[1], (string) $row[2]],
            $this->observer->fetchAllNumeric("SELECT {$kind}_id, rating, rated_at FROM {$kind}_ratings WHERE user_id = ? ORDER BY {$kind}_id", [$member]),
        );
    }

    /** Whether another session holds a lock on the row that a lock of $strength conflicts with. */
    private function isLocked(string $table, string $id, string $strength): bool
    {
        try {
            $this->observer->executeQuery(sprintf('SELECT id FROM %s WHERE id = ? %s NOWAIT', $table, $strength), [$id])->free();
        } catch (DriverException $e) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, $e->getSQLState(), $e->getMessage());

            return true;
        }

        return false;
    }
}
