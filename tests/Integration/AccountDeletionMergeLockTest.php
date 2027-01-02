<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Infrastructure\Doctrine\ActivityAccountDeletionLock;
use App\Activity\Infrastructure\Doctrine\AlbumActivityMerge;
use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Activity\Infrastructure\Doctrine\MusicDeletionLock;
use App\Activity\Infrastructure\Doctrine\RatingStore;
use App\Recommendation\Infrastructure\Doctrine\RecommendationAccountDeletionLock;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\ArtistMergeRace;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyDeletionRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * An album or artist merge and the deletion of a member whose plays, loves and ratings the merge
 * moves both complete, and so does a deletion of an album, a song or an artist beside it. The merge runs in
 * the test process through the production services, and pauses before a chosen statement; a child process deletes the member's account through the production
 * account deletion over its own PostgreSQL session, and the test waits until that session waits
 * on the merge before the merge goes on.
 *
 * The deletion's cascades reach these tables in the order of their triggers' names, which carry
 * the triggers' OIDs: a fresh installation reaches plays first, one whose OIDs gained a digit
 * between the migrations reaches the loves first. Every race runs in both orders.
 *
 * The schema copies the users, party and transcode tables the deletion reaches, with the foreign
 * keys among them, and the catalog, play, love and rating tables a merge writes without their PGroonga
 * indexes, with the foreign keys a merge and the deletion meet on added back.
 */
final class AccountDeletionMergeLockTest extends TestCase
{
    /** The album merge's move of the source's plays, after the folds of its duplicate songs. */
    private const string ALBUM_PLAYS_MOVE = '/^UPDATE media_activities SET album_id\b/';

    /** The album merge's move of the source's loves, after its plays. */
    private const string ALBUM_LOVES_MOVE = '/^DELETE FROM album_loves\b/';

    /** The artist merge's move of the source's loves, after its plays. */
    private const string ARTIST_LOVES_MOVE = '/^DELETE FROM artist_loves\b/';

    /** The tables a merge moves a member's rows in, as the deletion's cascades reach them on a fresh installation. */
    private const array MEMBER_TABLES = [
        'media_activities', 'song_loves', 'album_loves', 'artist_loves', 'song_ratings', 'album_ratings', 'artist_ratings',
        'recommendations',
    ];

    /** The album merge's move of the source's ratings, after its loves. */
    private const string ALBUM_RATINGS_MOVE = '/^DELETE FROM album_ratings\b/';

    /** The update that moves the recommendations of the source and its copies, the merge's last write of a member's row. */
    private const string RECOMMENDATIONS_MOVE = '/\bUPDATE recommendations\b/';

    private Connection $observer;
    private Connection $merger;
    private EntityManager $manager;
    private int $mergerPid;
    private string $schema;
    private string $tag;

    /** @var array<string, \Closure(): void> what runs before the first statement each pattern matches */
    private array $pauses = [];

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    /** The statement the deletion ran when it waited on the merge. */
    private ?string $deletionWaitedIn = null;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->tag = random_bytes(4) |> bin2hex(...);
        $this->schema = 'deletion_merge_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        PartyDeletionRace::createSchema($this->observer, $this->schema);
        MatchApplyRace::copyTables($this->observer);
        foreach (['playlists', 'playlist_song', 'playlist_collaborators', 'lyrics'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->observer, $table);
        }
        foreach ([
            'ALTER TABLE songs ADD CONSTRAINT fk_songs_album_id FOREIGN KEY (album_id) REFERENCES albums (id) ON DELETE CASCADE',
            'ALTER TABLE playlist_song ADD CONSTRAINT fk_playlist_song_song_id FOREIGN KEY (song_id) REFERENCES songs (id) ON DELETE CASCADE',
            'ALTER TABLE lyrics ADD CONSTRAINT fk_lyrics_song_id FOREIGN KEY (song_id) REFERENCES songs (id) ON DELETE CASCADE',
            'ALTER TABLE media_activities ADD CONSTRAINT fk_media_activities_album_id FOREIGN KEY (album_id) REFERENCES albums (id) ON DELETE SET NULL',
            'ALTER TABLE media_activities ADD CONSTRAINT fk_media_activities_artist_id FOREIGN KEY (artist_id) REFERENCES artists (id) ON DELETE SET NULL',
            'ALTER TABLE media_activities ADD CONSTRAINT fk_media_activities_song_id FOREIGN KEY (song_id) REFERENCES songs (id) ON DELETE SET NULL',
            'ALTER TABLE song_loves ADD CONSTRAINT fk_song_loves_song_id FOREIGN KEY (song_id) REFERENCES songs (id) ON DELETE CASCADE',
            'ALTER TABLE album_loves ADD CONSTRAINT fk_album_loves_album_id FOREIGN KEY (album_id) REFERENCES albums (id) ON DELETE CASCADE',
            'ALTER TABLE artist_loves ADD CONSTRAINT fk_artist_loves_artist_id FOREIGN KEY (artist_id) REFERENCES artists (id) ON DELETE CASCADE',
            'ALTER TABLE song_ratings ADD CONSTRAINT fk_song_ratings_song_id FOREIGN KEY (song_id) REFERENCES songs (id) ON DELETE CASCADE',
            'ALTER TABLE album_ratings ADD CONSTRAINT fk_album_ratings_album_id FOREIGN KEY (album_id) REFERENCES albums (id) ON DELETE CASCADE',
            'ALTER TABLE artist_ratings ADD CONSTRAINT fk_artist_ratings_artist_id FOREIGN KEY (artist_id) REFERENCES artists (id) ON DELETE CASCADE',
        ] as $key) {
            $this->observer->executeStatement($key);
        }

        $this->merger = $this->pausingConnection();
        $this->mergerPid = (int) $this->merger->fetchOne('SELECT pg_backend_pid()');
        $this->manager = ArtistImportIdentityRace::entityManager($this->merger);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['process']) && proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
        }
        if (isset($this->merger)) {
            while ($this->merger->isTransactionActive()) {
                $this->merger->rollBack();
            }
            $this->merger->close();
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

    /** @return iterable<string, array{list<string>}> the order in which the deletion's cascades reach the tables */
    public static function cascadeOrders(): iterable
    {
        yield 'plays before loves' => [self::MEMBER_TABLES];
        yield 'loves before plays' => [[...array_slice(self::MEMBER_TABLES, 1), self::MEMBER_TABLES[0]]];
    }

    /**
     * The member played only the source's copy of the target's song. The merge has folded that
     * play into a play of the target's song, which leaves it on the source album until the album
     * move, when the deletion starts. Both complete: the other member's play of the copy is now a
     * play of the target's song on the target, and the deleted member's rows are gone.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('cascadeOrders')]
    public function testADeletionWhileTheAlbumMergeHoldsThePlayItFoldedBothComplete(array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $departing = $this->member();
        $staying = $this->member();
        $this->play($departing['id'], song: $seed['duplicate'], album: $seed['source']);
        $stayingPlay = $this->play($staying['id'], song: $seed['duplicate'], album: $seed['source'], count: 2);
        $this->pauses[self::ALBUM_PLAYS_MOVE] = $this->deletionOf($departing);

        $merged = AlbumMergeRace::merge($this->manager, $seed['target'], $seed['source']);

        $this->assertBothComplete(['merged' => $seed['target']], $merged, $departing['id']);
        self::assertSame([[$stayingPlay, $seed['kept'], $seed['target'], 2]], $this->playsOf($staying['id']));
    }

    /** @return iterable<string, array{bool, list<string>}> whether the play of the copy has the lower ID, and the cascades' order */
    public static function playOrders(): iterable
    {
        foreach (self::cascadeOrders() as $order => [$cascades]) {
            yield 'the copy\'s play first, ' . $order => [true, $cascades];
            yield 'the moved song\'s play first, ' . $order => [false, $cascades];
        }
    }

    /**
     * The member played the source's copy of the target's song and a song the album move carries.
     * The deletion starts once the merge has folded the copy's play and before it moves the
     * album's plays. Both complete, whichever play has the lower ID.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('playOrders')]
    public function testADeletionBetweenTheFoldsAndTheAlbumMoveBothComplete(bool $copyFirst, array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $departing = $this->member();
        [$lower, $higher] = self::ascending(2);
        $this->play($departing['id'], song: $seed['duplicate'], album: $seed['source'], id: $copyFirst ? $lower : $higher);
        $this->play($departing['id'], song: $seed['moved'], album: $seed['source'], id: $copyFirst ? $higher : $lower);
        $this->pauses[self::ALBUM_PLAYS_MOVE] = $this->deletionOf($departing);

        $merged = AlbumMergeRace::merge($this->manager, $seed['target'], $seed['source']);

        $this->assertBothComplete(['merged' => $seed['target']], $merged, $departing['id']);
    }

    /**
     * A match apply merges two artists in one transaction, as it applies its artist actions: it
     * locks both sources' rows, then their plays and loves, then merges one after the other. The
     * member holds plays and loves of
     * both, the second artist's stored first and with the lower IDs. The deletion starts between
     * the two merges, and both complete.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('cascadeOrders')]
    public function testADeletionBetweenTwoArtistMergesOfAMatchApplyBothComplete(array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $target = MatchApplyRace::insertArtist($this->observer, 'Headhunterz ' . $this->tag);
        $first = MatchApplyRace::insertArtist($this->observer, 'HeadHunterz ' . $this->tag);
        $second = MatchApplyRace::insertArtist($this->observer, 'Head Hunterz ' . $this->tag);
        $departing = $this->member();
        [$lower, $higher] = self::ascending(2);
        $this->play($departing['id'], artist: $second, id: $lower);
        $this->play($departing['id'], artist: $first, id: $higher);
        $this->love('artist', $departing['id'], $second, '2026-11-01 10:00:00+00');
        $this->love('artist', $departing['id'], $first, '2026-11-02 10:00:00+00');
        $merges = ArtistMergeRace::merges($this->manager);

        $applied = $this->outcome(function () use ($merges, $target, $first, $second, $departing): void {
            $this->merger->transactional(function () use ($merges, $target, $first, $second, $departing): void {
                $sources = [Uuid::fromString($first), Uuid::fromString($second)];
                self::assertCount(2, $merges->lockUncredited($sources));
                $merges->lockMemberRows($sources);
                $removals = [$merges->merge(Uuid::fromString($first), Uuid::fromString($target))];
                $this->deletionOf($departing)();
                $removals[] = $merges->merge(Uuid::fromString($second), Uuid::fromString($target));
                self::assertCount(2, $removals);
            });
        });

        $this->assertBothComplete('committed', $applied, $departing['id']);
    }

    /** @return iterable<string, array{bool, list<string>}> whether the merge pauses after its plays statement rather than after its loves statements, and the cascades' order */
    public static function pausesAndCascadeOrders(): iterable
    {
        foreach (self::cascadeOrders() as $order => [$cascades]) {
            yield 'paused after the plays, ' . $order => [true, $cascades];
            yield 'paused after the loves, ' . $order => [false, $cascades];
        }
    }

    /**
     * The member played a song the album move carries and loves the source album. The deletion
     * starts once the merge has moved the plays, or once it has moved the plays and the loves.
     * Both complete.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('pausesAndCascadeOrders')]
    public function testADeletionWhileTheAlbumMergeMovesTheMembersPlaysAndLovesBothComplete(bool $afterPlays, array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $departing = $this->member();
        $this->play($departing['id'], song: $seed['moved'], album: $seed['source']);
        $this->love('album', $departing['id'], $seed['source']);
        $deletion = $this->deletionOf($departing);
        if ($afterPlays) {
            $this->pauses[self::ALBUM_LOVES_MOVE] = $deletion;
        }

        $merged = AlbumMergeRace::merge($this->manager, $seed['target'], $seed['source'], $afterPlays ? null : $deletion);

        $this->assertBothComplete(['merged' => $seed['target']], $merged, $departing['id']);
    }

    /**
     * The member played a song of the source artist and loves the artist. The deletion starts
     * once the merge has moved the plays, or once it has moved the plays and the loves. Both
     * complete.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('pausesAndCascadeOrders')]
    public function testADeletionWhileTheArtistMergeMovesTheMembersPlaysAndLovesBothComplete(bool $afterPlays, array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $target = MatchApplyRace::insertArtist($this->observer, 'Headhunterz ' . $this->tag);
        $source = MatchApplyRace::insertArtist($this->observer, 'HeadHunterz ' . $this->tag);
        $departing = $this->member();
        $this->play($departing['id'], artist: $source);
        $this->love('artist', $departing['id'], $source);
        $deletion = $this->deletionOf($departing);
        if ($afterPlays) {
            $this->pauses[self::ARTIST_LOVES_MOVE] = $deletion;
        }
        $merges = ArtistMergeRace::merges($this->manager);

        $merged = $this->outcome(function () use ($merges, $source, $target, $afterPlays, $deletion): void {
            $this->merger->transactional(static function () use ($merges, $source, $target, $afterPlays, $deletion): void {
                $merges->lockInIdOrder([Uuid::fromString($source), Uuid::fromString($target)]);
                $removal = $merges->merge(Uuid::fromString($source), Uuid::fromString($target));
                self::assertSame([], $removal->imagesToDiscard);
                if (!$afterPlays) {
                    $deletion();
                }
            });
        });

        $this->assertBothComplete('committed', $merged, $departing['id']);
    }

    /**
     * The member played a song of the source artist and recommends the artist. The merge takes the play first, as the
     * deletion does, and has moved it when the deletion starts.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('cascadeOrders')]
    public function testADeletionWhileTheArtistMergeMovesTheMembersPlayAndRecommendationBothComplete(array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $target = MatchApplyRace::insertArtist($this->observer, 'Headhunterz ' . $this->tag);
        $source = MatchApplyRace::insertArtist($this->observer, 'HeadHunterz ' . $this->tag);
        $departing = $this->member();
        $this->play($departing['id'], artist: $source);
        $this->recommend($departing['id'], 'artist', $source, 'album', new Uuid()->toString());
        $this->pauses[self::RECOMMENDATIONS_MOVE] = $this->deletionOf($departing);
        $merges = ArtistMergeRace::merges($this->manager);

        $merged = $this->outcome(function () use ($merges, $source, $target): void {
            $this->merger->transactional(static function () use ($merges, $source, $target): void {
                $removal = $merges->merge(Uuid::fromString($source), Uuid::fromString($target));
                self::assertSame([], $removal->imagesToDiscard);
            });
        });

        $this->assertBothComplete('committed', $merged, $departing['id']);
    }

    /** @return iterable<string, array{list<string>}> the order in which the deletion's cascades reach the rating tables */
    public static function ratingCascadeOrders(): iterable
    {
        yield 'song ratings first' => [self::MEMBER_TABLES];
        yield 'album ratings first' => [array_reverse(self::MEMBER_TABLES)];
    }

    /**
     * The member holds nothing but ratings, of the source album and of its copy of the target's
     * song. The merge has moved the song's rating when the deletion starts, and moves the album's
     * after. Both complete, whichever of the two the deletion's cascades reach first.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('ratingCascadeOrders')]
    public function testADeletionWhileTheAlbumMergeMovesTheMembersRatingsBothComplete(array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $departing = $this->member();
        AlbumMergeRace::rate($this->observer, 'song', $departing['id'], $seed['duplicate'], 5);
        AlbumMergeRace::rate($this->observer, 'album', $departing['id'], $seed['source'], 4);
        $this->pauses[self::ALBUM_RATINGS_MOVE] = $this->deletionOf($departing);

        $merged = AlbumMergeRace::merge($this->manager, $seed['target'], $seed['source']);

        $this->assertBothComplete(['merged' => $seed['target']], $merged, $departing['id'], 'rated.song_id FROM song_ratings rated WHERE rated.user_id');
    }

    /**
     * The member holds nothing but recommendations, one of which names the source at one end and its copy
     * at the other. The merge has deleted the last one when the deletion starts, and moves the others after.
     *
     * @param list<string> $cascades
     */
    #[DataProvider('cascadeOrders')]
    public function testADeletionWhileTheAlbumMergeMovesTheMembersRecommendationsBothComplete(array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $departing = $this->member();
        $this->recommend($departing['id'], 'song', $seed['duplicate'], 'album', $seed['source']);
        $this->recommend($departing['id'], 'album', $seed['source'], 'song', $seed['moved']);
        $this->recommend($departing['id'], 'song', $seed['duplicate'], 'song', $seed['kept']);
        $this->pauses[self::RECOMMENDATIONS_MOVE] = $this->deletionOf($departing);

        $merged = AlbumMergeRace::merge($this->manager, $seed['target'], $seed['source']);

        $this->assertBothComplete(['merged' => $seed['target']], $merged, $departing['id'], 'rec.id FROM recommendations rec WHERE rec.user_id');
    }

    /** A match apply that merges two artists the member recommends locks both recommendations before the first merge. */
    public function testADeletionBetweenTwoArtistMergesThatMoveTheMembersRecommendationsBothComplete(): void
    {
        $this->cascadeFromUsers(self::MEMBER_TABLES);
        $target = MatchApplyRace::insertArtist($this->observer, 'Headhunterz ' . $this->tag);
        $sources = [
            MatchApplyRace::insertArtist($this->observer, 'HeadHunterz ' . $this->tag),
            MatchApplyRace::insertArtist($this->observer, 'Head Hunterz ' . $this->tag),
        ];
        $departing = $this->member();
        foreach (array_reverse($sources) as $source) {
            $this->recommend($departing['id'], 'artist', $source, 'album', new Uuid()->toString());
        }
        $merges = ArtistMergeRace::merges($this->manager);

        $applied = $this->outcome(function () use ($merges, $target, $sources, $departing): void {
            $this->merger->transactional(function () use ($merges, $target, $sources, $departing): void {
                $ids = array_map(Uuid::fromString(...), $sources);
                self::assertCount(2, $merges->lockUncredited($ids));
                $merges->lockMemberRows($ids);
                $removals = [$merges->merge($ids[0], Uuid::fromString($target))];
                $this->deletionOf($departing)();
                $removals[] = $merges->merge($ids[1], Uuid::fromString($target));
                self::assertCount(2, $removals);
            });
        });

        $this->assertBothComplete('committed', $applied, $departing['id'], 'rec.id FROM recommendations rec WHERE rec.user_id');
    }

    /** @return iterable<string, array{'album'|'song'|'artist', list<string>}> the item an administrator deletes, and the order in which the account deletion's cascades reach the tables */
    public static function deletedItems(): iterable
    {
        foreach (['album', 'song', 'artist'] as $kind) {
            foreach (self::cascadeOrders() as $order => [$cascades]) {
                yield $kind . ', ' . $order => [$kind, $cascades];
            }
        }
    }

    /**
     * An administrator deletes an album, a song or an artist that the member played, loves and rated. The
     * account deletion starts just before the item's row goes, whose cascades would take the member's rows
     * in an order of their own.
     *
     * @param 'album'|'song'|'artist' $kind
     * @param list<string>            $cascades
     */
    #[DataProvider('deletedItems')]
    public function testADeletionWhileAnItemTheMemberPlayedLovesAndRatedIsDeletedBothComplete(string $kind, array $cascades): void
    {
        $this->cascadeFromUsers($cascades);
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $artist = MatchApplyRace::insertArtist($this->observer, 'Headhunterz ' . $this->tag);
        $departing = $this->member();
        [$lower, $higher] = self::ascending(2);
        $this->play($departing['id'], song: $seed['moved'], album: $seed['source'], artist: $artist, id: $higher);
        $this->play($departing['id'], song: $seed['duplicate'], album: $seed['source'], artist: $artist, id: $lower);
        foreach (['song' => $seed['moved'], 'album' => $seed['source'], 'artist' => $artist] as $marked => $item) {
            AlbumMergeRace::love($this->observer, $marked, $departing['id'], $item);
            AlbumMergeRace::rate($this->observer, $marked, $departing['id'], $item, 4);
        }
        $services = MatchApplyRace::services($this->manager, null);
        $this->pauses['/^DELETE FROM ' . $kind . 's\b/'] = $this->deletionOf($departing);

        $deleted = $this->outcome(function () use ($services, $kind, $seed, $artist): void {
            $item = Uuid::fromString(['album' => $seed['source'], 'song' => $seed['moved'], 'artist' => $artist][$kind]);
            $delete = static fn () => $services[$kind . 's']->delete($services[$kind . 's']->findByUuid($item) ?? self::fail('The item is stored.'));
            // An artist's service opens its own transaction; the album's and the song's handlers open theirs.
            $kind === 'artist' ? $delete() : $this->merger->transactional($delete);
        });

        $this->assertBothComplete('committed', $deleted, $departing['id']);
        self::assertSame(0, (int) $this->observer->fetchOne("SELECT count(*) FROM {$kind}s WHERE id = ?", [['album' => $seed['source'], 'song' => $seed['moved'], 'artist' => $artist][$kind]]));
    }

    /** The lock takes what names the album or one of its songs, whoever it belongs to, and nothing else. */
    public function testTheLockOfAnAlbumsDeletionTakesTheMarksOfTheAlbumAndItsSongsAndNoOther(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $member = $this->member()['id'];
        $plays = array_map(fn (string $song): string => $this->play($member, song: $song), ['of the album' => $seed['moved'], 'of another' => $seed['kept']]);
        foreach (['moved' => 'source', 'kept' => 'target'] as $song => $album) {
            AlbumMergeRace::love($this->observer, 'song', $member, $seed[$song]);
            AlbumMergeRace::rate($this->observer, 'song', $member, $seed[$song], 4);
            $this->love('album', $member, $seed[$album]);
            AlbumMergeRace::rate($this->observer, 'album', $member, $seed[$album], 4);
        }

        $this->merger->beginTransaction();
        $clock = new NativeClock();
        new MusicDeletionLock($this->merger, new LoveStore($this->manager, $clock), new RatingStore($this->manager, $clock))
            ->lock([Uuid::fromString($seed['source'])], [Uuid::fromString($seed['duplicate']), Uuid::fromString($seed['moved'])]);

        $marks = fn (string $song, string $album): array => [
            $this->isLocked('song_loves', ['song_id' => $seed[$song]]), $this->isLocked('song_ratings', ['song_id' => $seed[$song]]),
            $this->isLocked('album_loves', ['album_id' => $seed[$album]]), $this->isLocked('album_ratings', ['album_id' => $seed[$album]]),
        ];
        self::assertSame(
            [['of the album' => true, 'of another' => false], [true, true, true, true], [false, false, false, false]],
            [array_map(fn (string $play): bool => $this->isLocked('media_activities', ['id' => $play]), $plays), $marks('moved', 'source'), $marks('kept', 'target')],
        );
    }

    public function testTheDeletionsLockTakesEveryPlayLoveAndRatingOfTheMemberAndNoOther(): void
    {
        $this->cascadeFromUsers(self::MEMBER_TABLES);
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $artist = MatchApplyRace::insertArtist($this->observer, 'Headhunterz ' . $this->tag);
        $departing = $this->member()['id'];
        $staying = $this->member()['id'];
        foreach ([$departing, $staying] as $member) {
            $this->play($member, song: $seed['moved'], album: $seed['source'], artist: $artist);
            AlbumMergeRace::love($this->observer, 'song', $member, $seed['moved']);
            $this->love('album', $member, $seed['source']);
            $this->love('artist', $member, $artist);
            foreach (['song' => $seed['moved'], 'album' => $seed['source'], 'artist' => $artist] as $kind => $item) {
                AlbumMergeRace::rate($this->observer, $kind, $member, $item, 4);
            }
            $this->recommend($member, 'song', $seed['moved'], 'album', $seed['source']);
        }

        $this->merger->beginTransaction();
        new ActivityAccountDeletionLock($this->merger)->lockFor(Uuid::fromString($departing));
        new RecommendationAccountDeletionLock($this->merger)->lockFor(Uuid::fromString($departing));

        self::assertSame(
            ['the member\'s rows' => array_fill(0, 8, true), 'another member\'s rows' => array_fill(0, 8, false)],
            ['the member\'s rows' => $this->lockedRowsOf($departing), 'another member\'s rows' => $this->lockedRowsOf($staying)],
        );
    }

    /**
     * The album merge's lock takes the plays its album move and its folds change, and the loves and
     * ratings of the source and its copies, and leaves the rest: a play of the kept song by a member
     * who never played the copy, a play of another album, and the marks of the target and its songs.
     */
    public function testTheAlbumMergesLockTakesThePlaysLovesAndRatingsTheMergeChangesAndNoOther(): void
    {
        $seed = AlbumMergeRace::seed($this->observer, $this->tag);
        $other = AlbumMergeRace::insertAlbum($this->observer, $seed['library'], 'Let It Be');
        $otherSong = AlbumMergeRace::insertSong($this->observer, $other, 'Get Back', 'get-back-' . $this->tag);
        [$listener, $member] = [$this->member()['id'], $this->member()['id']];
        $plays = [
            'a play of a song the album move carries' => $this->play($listener, song: $seed['moved'], album: $seed['source']),
            'a play of the copy' => $this->play($listener, song: $seed['duplicate'], album: $seed['source']),
            'the copy\'s listener\'s play of the kept song' => $this->play($listener, song: $seed['kept'], album: $seed['target']),
            'another member\'s play of the kept song' => $this->play($member, song: $seed['kept'], album: $seed['target']),
            'a play of another album' => $this->play($listener, song: $otherSong, album: $other),
        ];
        foreach ([$seed['duplicate'], $seed['kept'], $seed['moved']] as $song) {
            AlbumMergeRace::love($this->observer, 'song', $member, $song);
            AlbumMergeRace::rate($this->observer, 'song', $member, $song, 4);
        }
        foreach ([$seed['source'], $seed['target']] as $album) {
            $this->love('album', $member, $album);
            AlbumMergeRace::rate($this->observer, 'album', $member, $album, 4);
        }

        $this->merger->beginTransaction();
        new AlbumActivityMerge($this->manager, new LoveStore($this->manager, new NativeClock()), new RatingStore($this->manager, new NativeClock()))
            ->lock(Uuid::fromString($seed['source']), [[Uuid::fromString($seed['duplicate']), Uuid::fromString($seed['kept'])]]);

        self::assertSame(
            [
                'a play of a song the album move carries' => true,
                'a play of the copy' => true,
                'the copy\'s listener\'s play of the kept song' => true,
                'another member\'s play of the kept song' => false,
                'a play of another album' => false,
                'a love of the copy' => true,
                'a love of the kept song' => false,
                'a love of a song the album move carries' => false,
                'a love of the source' => true,
                'a love of the target' => false,
                'a rating of the copy' => true,
                'a rating of the kept song' => false,
                'a rating of a song the album move carries' => false,
                'a rating of the source' => true,
                'a rating of the target' => false,
            ],
            [
                ...array_map(fn (string $play): bool => $this->isLocked('media_activities', ['id' => $play]), $plays),
                'a love of the copy' => $this->isLocked('song_loves', ['song_id' => $seed['duplicate'], 'user_id' => $member]),
                'a love of the kept song' => $this->isLocked('song_loves', ['song_id' => $seed['kept'], 'user_id' => $member]),
                'a love of a song the album move carries' => $this->isLocked('song_loves', ['song_id' => $seed['moved'], 'user_id' => $member]),
                'a love of the source' => $this->isLocked('album_loves', ['album_id' => $seed['source'], 'user_id' => $member]),
                'a love of the target' => $this->isLocked('album_loves', ['album_id' => $seed['target'], 'user_id' => $member]),
                'a rating of the copy' => $this->isLocked('song_ratings', ['song_id' => $seed['duplicate'], 'user_id' => $member]),
                'a rating of the kept song' => $this->isLocked('song_ratings', ['song_id' => $seed['kept'], 'user_id' => $member]),
                'a rating of a song the album move carries' => $this->isLocked('song_ratings', ['song_id' => $seed['moved'], 'user_id' => $member]),
                'a rating of the source' => $this->isLocked('album_ratings', ['album_id' => $seed['source'], 'user_id' => $member]),
                'a rating of the target' => $this->isLocked('album_ratings', ['album_id' => $seed['target'], 'user_id' => $member]),
            ],
        );
    }

    /**
     * The artist merge port's locks of the artists take their rows and none of their plays or loves,
     * which a hand change to an artist's credits would then hold while it waits for a song's row.
     * lockMemberRows() takes the plays and loves of the artists it names, and no others.
     */
    public function testTheArtistMergePortLocksPlaysAndLovesOnlyForTheArtistsItIsToldToMergeOrRemove(): void
    {
        $merged = MatchApplyRace::insertArtist($this->observer, 'HeadHunterz ' . $this->tag);
        $kept = MatchApplyRace::insertArtist($this->observer, 'Headhunterz ' . $this->tag);
        $member = $this->member()['id'];
        foreach ([$merged, $kept] as $artist) {
            $this->play($member, artist: $artist);
            $this->love('artist', $member, $artist);
            AlbumMergeRace::rate($this->observer, 'artist', $member, $artist, 4);
        }
        $rowsOf = fn (string $artist): array => [
            $this->isLocked('media_activities', ['artist_id' => $artist]),
            $this->isLocked('artist_loves', ['artist_id' => $artist, 'user_id' => $member]),
            $this->isLocked('artist_ratings', ['artist_id' => $artist, 'user_id' => $member]),
        ];
        $merges = ArtistMergeRace::merges($this->manager);

        $this->merger->beginTransaction();
        $merges->lockInIdOrder([Uuid::fromString($merged), Uuid::fromString($kept)]);
        self::assertCount(1, $merges->lockUncredited([Uuid::fromString($merged)]));
        $afterLock = [$rowsOf($merged), $rowsOf($kept)];
        $merges->lockMemberRows([Uuid::fromString($merged)]);

        self::assertSame(
            ['after the locks of the artists' => [[false, false, false], [false, false, false]], 'after lockMemberRows() of one' => [[true, true, true], [false, false, false]]],
            ['after the locks of the artists' => $afterLock, 'after lockMemberRows() of one' => [$rowsOf($merged), $rowsOf($kept)]],
        );
    }

    /**
     * Asserts that the merge ended as expected, that the deletion it raced completed, and that
     * the member's account, plays, loves and ratings are gone.
     *
     * @param array<string, mixed>|string $expected
     * @param array<string, mixed>|string $merged
     */
    private function assertBothComplete(array|string $expected, array|string $merged, string $member, string $waitedFor = 'activity.id FROM media_activities activity WHERE activity.user_id'): void
    {
        self::assertSame([], array_keys($this->pauses), 'The merge reached every statement it was to pause before.');
        self::assertNotSame([], $this->children, 'The deletion ran.');
        $deletion = array_shift($this->children);
        $deleted = ArtistImportIdentityRace::finish($deletion, $this->observer);
        self::assertSame(['merge' => $expected, 'deletion' => ['done' => true]], ['merge' => $merged, 'deletion' => $deleted]);
        self::assertSame(
            ['users' => 0, ...array_fill_keys(self::MEMBER_TABLES, 0)],
            $this->rowsOf($member),
        );
        self::assertStringStartsWith(
            'SELECT ' . $waitedFor,
            (string) $this->deletionWaitedIn,
            'The deletion waits for the merge in its lock of the first rows both change, before it holds any of them.',
        );
    }

    /**
     * Adds the foreign keys of the tables a merge writes to users in this order, which their
     * triggers' names then follow. Created at once, the keys' triggers take OIDs of one digit
     * count unless the counter just gained a digit, so a second try settles the order.
     *
     * @param list<string> $tables
     */
    private function cascadeFromUsers(array $tables): void
    {
        for ($attempt = 1; ; ++$attempt) {
            foreach ($tables as $table) {
                $this->observer->executeStatement(sprintf(
                    'ALTER TABLE %1$s ADD CONSTRAINT fk_%1$s_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE',
                    $table,
                ));
            }
            $fired = $this->cascadeOrder();
            if ($fired === $tables || $attempt === 2) {
                break;
            }
            foreach ($tables as $table) {
                $this->observer->executeStatement(sprintf('ALTER TABLE %1$s DROP CONSTRAINT fk_%1$s_user_id', $table));
            }
        }
        self::assertSame($tables, $fired, 'A deletion from users reaches the tables in this order.');
    }

    /** @return list<string> the tables a merge writes, in the order a deletion from users fires their foreign keys' actions */
    private function cascadeOrder(): array
    {
        return array_map(strval(...), $this->observer->fetchFirstColumn(
            <<<'SQL'
                SELECT owner.relname
                FROM pg_trigger trigger_row
                JOIN pg_constraint constraint_row ON constraint_row.oid = trigger_row.tgconstraint
                JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                WHERE trigger_row.tgrelid = CAST(:users AS regclass)
                  AND trigger_row.tgisinternal
                  AND trigger_row.tgtype & 8 <> 0
                  AND owner.relname = ANY(CAST(:tables AS text[]))
                ORDER BY trigger_row.tgname COLLATE "C"
                SQL,
            ['users' => $this->schema . '.users', 'tables' => '{' . implode(',', self::MEMBER_TABLES) . '}'],
        ));
    }

    /**
     * The deletion of the member's account, to run while the merge holds the member's rows: it
     * starts the production account deletion in a child process and returns once the child waits
     * on the merge's session.
     *
     * @param array{id: string, email: string} $member
     *
     * @return \Closure(): void
     */
    private function deletionOf(array $member): \Closure
    {
        return function () use ($member): void {
            $deletion = PartyDeletionRace::start($this->schema, 'delete', $member['email']);
            $this->children[] = $deletion;
            $waiting = BlockedLockWait::await($this->observer, $deletion, $this->mergerPid);
            $this->deletionWaitedIn = (string) $this->observer->fetchOne('SELECT query FROM pg_stat_activity WHERE pid = ?', [$waiting['pid']]);
        };
    }

    /**
     * Runs the merge's transaction and answers "committed", or the SQLSTATE that ended it.
     *
     * @param \Closure(): void $transaction
     */
    private function outcome(\Closure $transaction): string
    {
        try {
            $transaction();
        } catch (DriverException $failure) {
            return $failure->getSQLState() . ' ' . $failure->getMessage();
        }

        return 'committed';
    }

    /**
     * A committed account, as a sign-up stores it.
     *
     * @return array{id: string, email: string}
     */
    private function member(): array
    {
        $id = new Uuid()->toString();
        $email = 'listener-' . $id . '@baander.app';
        $this->observer->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Listener', ?, 'test-only', now(), now())",
            [$id, new PublicId()->toString(), $email],
        );

        return ['id' => $id, 'email' => $email];
    }

    /** Stores the member's plays of the song, album or artist, as the player records them; returns the play's ID. */
    private function play(string $member, ?string $song = null, ?string $album = null, ?string $artist = null, int $count = 3, ?string $id = null): string
    {
        $id ??= new Uuid()->toString();
        $this->observer->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, album_id, artist_id, play_count, last_played_at, last_platform, last_player, created_at, updated_at) VALUES (?, ?, ?, 'play', ?, ?, ?, ?, '2026-11-02 21:15:00+00', 'web', 'Firefox', now(), now())",
            [$id, new PublicId()->toString(), $member, $song, $album, $artist, $count],
        );

        return $id;
    }

    /** @param 'album'|'artist' $kind */
    private function love(string $kind, string $member, string $item, string $lovedAt = '2026-11-01 10:00:00+00'): void
    {
        $this->observer->executeStatement(
            sprintf('INSERT INTO %1$s_loves (%1$s_id, user_id, loved_at) VALUES (?, ?, ?)', $kind),
            [$item, $member, $lovedAt],
        );
    }

    private function recommend(string $member, string $sourceType, string $source, string $targetType, string $target): void
    {
        $this->observer->executeStatement(
            "INSERT INTO recommendations (id, public_id, user_id, source_type, source_id, target_type, target_id, origin, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'member', now(), now())",
            [new Uuid()->toString(), new PublicId()->toString(), $member, $sourceType, $source, $targetType, $target],
        );
    }

    /** @return list<array{string, string|null, string|null, int}> the ID, song, album and count of each of the member's plays */
    private function playsOf(string $member): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], $row[1] === null ? null : (string) $row[1], $row[2] === null ? null : (string) $row[2], (int) $row[3]],
            $this->observer->fetchAllNumeric('SELECT id, song_id, album_id, play_count FROM media_activities WHERE user_id = ? ORDER BY id', [$member]),
        );
    }

    /** @return array<string, int> the member's account and the member's rows in each table a merge writes */
    private function rowsOf(string $member): array
    {
        $rows = ['users' => (int) $this->observer->fetchOne('SELECT count(*) FROM users WHERE id = ?', [$member])];
        foreach (self::MEMBER_TABLES as $table) {
            $rows[$table] = (int) $this->observer->fetchOne("SELECT count(*) FROM {$table} WHERE user_id = ?", [$member]);
        }

        return $rows;
    }

    /** @return list<bool> whether another session holds the member's plays, song loves, album loves and artist loves locked */
    private function lockedRowsOf(string $member): array
    {
        return array_map(fn (string $table): bool => $this->isLocked($table, ['user_id' => $member]), self::MEMBER_TABLES);
    }

    /**
     * Whether another session holds the row FOR UPDATE, the one mode FOR KEY SHARE waits for.
     *
     * @param array<string, string> $key the columns that pick the row
     */
    private function isLocked(string $table, array $key): bool
    {
        $columns = array_keys($key);
        $where = implode(' AND ', array_map(static fn (string $column): string => $column . ' = ?', $columns));
        try {
            $this->observer->executeQuery("SELECT 1 FROM {$table} WHERE {$where} FOR KEY SHARE NOWAIT", array_values($key))->free();
        } catch (DriverException $refused) {
            if ($refused->getSQLState() === '55P03') {
                return true;
            }
            throw $refused;
        }

        return false;
    }

    /** @return list<string> new IDs in the order PostgreSQL sorts uuid, as their strings sort */
    private static function ascending(int $count): array
    {
        $ids = array_map(static fn (): string => Uuid::v4()->toString(), range(1, $count));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * A connection to the test's schema that runs the pause registered for the first statement
     * matching its pattern before it sends that statement.
     */
    private function pausingConnection(): Connection
    {
        CustomTypesRegistrar::register();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new BaanderDriverMiddleware(), self::statementObserver($this->reached(...))]);
        $connection = RecordedConnection::open(
            new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('OUTBOX_TEST_DATABASE_URL')),
            $configuration,
        );
        $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        // Bounds a wait no deadlock check ends; the merge then fails on the timeout.
        $connection->executeStatement("SET lock_timeout = '10s'");

        return $connection;
    }

    private function reached(string $sql): void
    {
        foreach ($this->pauses as $pattern => $pause) {
            if (preg_match($pattern, $sql) === 1) {
                unset($this->pauses[$pattern]);
                $pause();
            }
        }
    }

    /** @param \Closure(string): void $reached called with each statement before the driver prepares or runs it */
    private static function statementObserver(\Closure $reached): Middleware
    {
        return new readonly class ($reached) implements Middleware {
            /** @param \Closure(string): void $reached */
            public function __construct(private \Closure $reached)
            {
            }

            public function wrap(Driver $driver): Driver
            {
                return new class ($driver, $this->reached) extends AbstractDriverMiddleware {
                    /** @param \Closure(string): void $reached */
                    public function __construct(Driver $driver, private readonly \Closure $reached)
                    {
                        parent::__construct($driver);
                    }

                    public function connect(#[\SensitiveParameter] array $params): DriverConnection
                    {
                        return new class (parent::connect($params), $this->reached) extends AbstractConnectionMiddleware {
                            /** @param \Closure(string): void $reached */
                            public function __construct(DriverConnection $connection, private readonly \Closure $reached)
                            {
                                parent::__construct($connection);
                            }

                            public function prepare(string $sql): Statement
                            {
                                ($this->reached)($sql);

                                return parent::prepare($sql);
                            }

                            public function query(string $sql): Result
                            {
                                ($this->reached)($sql);

                                return parent::query($sql);
                            }

                            public function exec(string $sql): int|string
                            {
                                ($this->reached)($sql);

                                return parent::exec($sql);
                            }
                        };
                    }
                };
            }
        };
    }
}
