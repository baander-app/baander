<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\ValueObject\RecommendationOrigin;
use App\Recommendation\Infrastructure\Doctrine\Repository\RecommendationRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\ArtistMergeRace;
use App\Tests\Fixtures\Catalog\GenreImportRace;
use App\Tests\Fixtures\Catalog\RetagLockRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An artist merge or removal deletes the artist's row last, and the database deletes its credits
 * with it and clears its plays. A credit or a first play that another session inserts for the artist in
 * the meantime must move with the merge or fail, rather than be deleted or cleared unseen, so the
 * merge port locks the artist's row FOR UPDATE before it moves anything. An insert that came first
 * holds the lock up; a later one waits for it and then finds the artist gone. Until a transaction
 * comes to its merges, its FOR NO KEY UPDATE lock of the artists lets those inserts pass.
 *
 * Where both artists hold the same love or recommendation, the merge keeps the target's, also one
 * another session stores under the target's key and commits while the merge moves the source's:
 * the merge's update waits for that session on the unique key, and once it commits the merge drops
 * the source's copy and completes. Each of those tests holds the target's row uncommitted in the
 * test session while the merge runs in a child process, waits until the child waits for it, then
 * ends the transaction.
 *
 * The tables copy the migrated ones with their unique and B-tree indexes but not their PGroonga
 * indexes or triggers; the foreign keys of credits and plays to artists are added back.
 */
final class ArtistMergeRaceTest extends TestCase
{
    private Connection $writer;
    private Connection $observer;
    private EntityManager $manager;
    private string $schema;
    private string $tag;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->tag = random_bytes(4) |> bin2hex(...);
        $this->schema = 'artist_merge_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // The credit count after the row lock sees a competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        // Every table the merge writes, so none of its statements reaches the shared public schema.
        foreach (['artists', 'albums', 'songs', 'artist_song', 'artist_album', 'artist_loves', 'artist_ratings', 'media_activities', 'recommendations'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->observer, $table);
        }
        foreach (['artist_song' => 'CASCADE', 'artist_album' => 'CASCADE', 'media_activities' => 'SET NULL'] as $table => $onDelete) {
            $this->observer->executeStatement(sprintf(
                'ALTER TABLE %1$s ADD CONSTRAINT fk_%1$s_artist_id FOREIGN KEY (artist_id) REFERENCES artists (id) ON DELETE %2$s',
                $table,
                $onDelete,
            ));
        }

        $this->writer = ArtistImportIdentityRace::connect($this->schema);
        $this->manager = ArtistImportIdentityRace::entityManager($this->writer);
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function mergeOrRemoval(): iterable
    {
        yield 'a merge' => [true];
        yield 'a removal' => [false];
    }

    /**
     * Without the row lock the insert would commit at once, and the artist's delete would take
     * the new credit with it.
     */
    #[DataProvider('mergeOrRemoval')]
    public function testACreditInsertedWhileAnUncreditedArtistIsLockedFailsInsteadOfBeingDeletedWithIt(bool $merge): void
    {
        $album = $this->storeAlbum();
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $this->storeSong($album, [[$target, 'primary', 'Headhunterz']]);
        $guestSong = $this->storeSong($album, []);
        $merges = ArtistMergeRace::merges($this->manager);

        $this->writer->beginTransaction();
        $merges->lockInIdOrder([Uuid::fromString($source), Uuid::fromString($target)]);
        self::assertEquals([Uuid::fromString($source)], $merges->lockUncredited([Uuid::fromString($source), Uuid::fromString($target)]));
        $child = ArtistMergeRace::start($this->schema, 'credit', $source, $guestSong);
        GenreImportRace::awaitLockWait($this->observer, $child);
        $removal = $merge
            ? $merges->merge(Uuid::fromString($source), Uuid::fromString($target))
            : (Uuid::fromString($source) |> $merges->remove(...));
        $this->writer->commit();

        self::assertSame(
            ['sqlstate' => '23503'],
            ArtistImportIdentityRace::finish($child, $this->observer),
            'The credit waited for the artist\'s row and then failed on its foreign key.',
        );
        self::assertSame([], $removal->imagesToDiscard);
        self::assertSame([$target], $this->artistIds());
        self::assertNotContains($guestSong, array_column($this->songCredits(), 0));
    }

    /**
     * A transaction that gives artists credits or merges one of them later holds their rows, and a member
     * plays songs of them for the first time. The plays are stored at once, also that of an artist which
     * the transaction gives its MusicBrainz ID. The merge that follows waits for a play that is not
     * committed yet, and takes it along.
     */
    public function testAFirstPlayPassesTheLockOfTheArtistsAndMovesWithTheMerge(): void
    {
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $this->writer->beginTransaction();
        ArtistMergeRace::merges($this->manager)->lockInIdOrder([Uuid::fromString($source), Uuid::fromString($target)]);
        $this->writer->executeStatement('UPDATE artists SET mbid = ?, updated_at = now() WHERE id = ?', [new Uuid()->toString(), $target]);

        $this->observer->executeStatement("SET lock_timeout = '100ms'");
        $played = [$this->storePlay($this->observer, $source), $this->storePlay($this->observer, $target)];
        $this->writer->commit();
        $this->writer->beginTransaction();
        $played[] = $this->storePlay($this->writer, $source);
        $merge = ArtistMergeRace::start($this->schema, 'merge', $source, $target);
        BlockedLockWait::await($this->observer, $merge, (int) $this->writer->fetchOne('SELECT pg_backend_pid()'));
        $this->writer->commit();

        self::assertSame(['merged' => true, 'imagesToDiscard' => []], ArtistImportIdentityRace::finish($merge, $this->observer));
        self::assertSame(
            array_fill_keys($played, $target),
            $this->observer->fetchAllKeyValue('SELECT id::text, artist_id::text FROM media_activities ORDER BY created_at'),
        );
    }

    /** Without the lock before its first statement, the merge would move the credits that it sees, and its delete take the new one along. */
    public function testACreditThatIsBeingStoredMovesWithTheMerge(): void
    {
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $songs = [$this->storeSong($this->storeAlbum(), [[$source, 'primary', 'HeadHunterz']]), $this->storeSong($this->storeAlbum(), [])];
        sort($songs);

        $this->writer->beginTransaction();
        $this->writer->executeStatement(
            "INSERT INTO artist_song (id, artist_id, song_id, role, credited_name) SELECT gen_random_uuid(), ?, id, 'primary', 'HeadHunterz' FROM songs WHERE id NOT IN (SELECT song_id FROM artist_song)",
            [$source],
        );
        $merge = ArtistMergeRace::start($this->schema, 'merge', $source, $target);
        BlockedLockWait::await($this->observer, $merge, (int) $this->writer->fetchOne('SELECT pg_backend_pid()'));
        $this->writer->commit();

        self::assertSame(['merged' => true, 'imagesToDiscard' => []], ArtistImportIdentityRace::finish($merge, $this->observer));
        self::assertSame(array_map(static fn (string $song): array => [$song, $target, 'primary', 'HeadHunterz'], $songs), $this->songCredits());
    }

    /**
     * The credit's foreign key check holds the artist's row FOR KEY SHARE until the credit
     * commits, so the lock waits for it. A credit count in the locking statement would read the
     * snapshot taken before the wait and miss the credit.
     */
    public function testTheLockSeesACreditCommittedWhileItWaitedForTheArtistsRow(): void
    {
        $album = $this->storeAlbum();
        $artist = $this->tagged('Post Malone, Luke Combs') |> $this->storeArtist(...);
        $song = $this->storeSong($album, []);

        $this->writer->beginTransaction();
        $this->insertCredit($this->writer, $artist, $song, 'primary', 'Post Malone, Luke Combs');
        $child = ArtistMergeRace::start($this->schema, 'uncredited', $artist);
        GenreImportRace::awaitLockWait($this->observer, $child);
        $this->writer->commit();

        self::assertSame([], ArtistImportIdentityRace::finish($child, $this->observer));
    }

    /** @return iterable<string, array{'source'|'target'}> */
    public static function recommendationEnds(): iterable
    {
        yield 'a recommendation from the artist' => ['source'];
        yield 'a recommendation to the artist' => ['target'];
    }

    /**
     * A member stores a recommendation of the target that duplicates one of the source's and has
     * not committed when the merge moves the source's recommendations at that end. Once the
     * member commits, the merge keeps the member's row, drops the source's copy, moves the
     * source's other recommendation as it was, and completes.
     *
     * @param 'source'|'target' $end
     */
    #[DataProvider('recommendationEnds')]
    public function testARecommendationAMemberCommitsUnderTheTargetWhileTheMergeMovesTheSourcesStaysAndTheMergeCompletes(string $end): void
    {
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $listener = (new Uuid())->toString();
        $album = $this->storeAlbum();
        $this->storeRecommendation(self::ends($end, $source, $album), $listener);
        $moved = $this->storeRecommendation(self::ends($end, $source, $this->storeAlbum()), $listener);
        $movedRow = $this->recommendations()[$moved];

        $this->writer->beginTransaction();
        $membersRecommendation = $this->storeMemberRecommendation(self::ends($end, $target, $album), $listener);
        $merge = ArtistMergeRace::start($this->schema, 'merge', $source, $target);
        $waiting = RetagLockRace::awaitLockWait($this->observer, $merge);

        self::assertSame('transactionid', $waiting['waitsOn'], 'The merge waits for the member\'s recommendation to commit.');
        self::assertStringContainsString('UPDATE recommendations rec', $this->statementOf($waiting['pid']));
        $this->writer->commit();

        self::assertSame(['merged' => true, 'imagesToDiscard' => []], ArtistImportIdentityRace::finish($merge, $this->observer));
        $rows = $this->recommendations();
        self::assertEqualsCanonicalizing([$membersRecommendation, $moved], array_keys($rows), 'The member\'s recommendation stays and the source\'s copy is gone.');
        self::assertSame(array_replace($movedRow, [$end . '_id' => $target]), $rows[$moved], 'The moved recommendation keeps everything but the artist.');
    }

    /**
     * The member's transaction rolls back instead, and the merge, which waited for it, moves the
     * source's recommendation to the target as it was.
     */
    public function testARecommendationRolledBackUnderTheTargetWhileTheMergeWaitedForItLeavesTheMergeToMoveTheSources(): void
    {
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $listener = (new Uuid())->toString();
        $album = $this->storeAlbum();
        $sourcesRecommendation = $this->storeRecommendation(self::ends('source', $source, $album), $listener);
        $row = $this->recommendations()[$sourcesRecommendation];

        $this->writer->beginTransaction();
        $this->storeMemberRecommendation(self::ends('source', $target, $album), $listener);
        $merge = ArtistMergeRace::start($this->schema, 'merge', $source, $target);
        self::assertSame('transactionid', RetagLockRace::awaitLockWait($this->observer, $merge)['waitsOn']);
        $this->writer->rollBack();

        self::assertSame(['merged' => true, 'imagesToDiscard' => []], ArtistImportIdentityRace::finish($merge, $this->observer));
        self::assertSame([$sourcesRecommendation => array_replace($row, ['source_id' => $target])], $this->recommendations());
    }

    /**
     * A member recommends the source while the merge holds it. The recommendation waits for the merge
     * and finds the artist gone. Without the lock on the artist it would be stored and name an artist
     * that no longer exists.
     */
    #[DataProvider('recommendationEnds')]
    public function testARecommendationOfTheSourceThatAMemberStoresDuringTheMergeFindsTheArtistGone(string $end): void
    {
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $other = $this->tagged('Wildstylez') |> $this->storeArtist(...);
        $merges = ArtistMergeRace::merges($this->manager);

        $this->writer->beginTransaction();
        $merges->lockInIdOrder([Uuid::fromString($source), Uuid::fromString($target)]);
        self::assertCount(1, $merges->lockUncredited([Uuid::fromString($source)]));
        $member = $end === 'source'
            ? ArtistMergeRace::start($this->schema, 'recommend', $source, $other)
            : ArtistMergeRace::start($this->schema, 'recommend', $other, $source);
        BlockedLockWait::await($this->observer, $member, (int) $this->writer->fetchOne('SELECT pg_backend_pid()'));
        $removal = $merges->merge(Uuid::fromString($source), Uuid::fromString($target));
        $this->writer->commit();

        self::assertSame(['notFound' => true], ArtistImportIdentityRace::finish($member, $this->observer));
        self::assertSame([], $removal->imagesToDiscard);
        self::assertSame([], $this->recommendations());
    }

    /** The member comes first: the merge waits until the recommendation is stored, and moves it. */
    #[DataProvider('recommendationEnds')]
    public function testAMergeWaitsForARecommendationOfTheSourceThatAMemberIsStoringAndMovesIt(string $end): void
    {
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $ends = self::ends($end, $source, $this->storeAlbum());
        $recommendations = new RecommendationRepository($this->manager);
        $recommendation = Recommendation::create(...$ends, score: 0.5, userId: new Uuid(), origin: RecommendationOrigin::Member);

        $this->writer->beginTransaction();
        self::assertTrue($recommendations->holdItems($recommendation));
        $merge = ArtistMergeRace::start($this->schema, 'merge', $source, $target);
        BlockedLockWait::await($this->observer, $merge, (int) $this->writer->fetchOne('SELECT pg_backend_pid()'));
        self::assertTrue($recommendations->insertUnlessStored($recommendation));
        $this->writer->commit();

        self::assertSame(['merged' => true, 'imagesToDiscard' => []], ArtistImportIdentityRace::finish($merge, $this->observer));
        self::assertSame([$recommendation->getId()->toString() => $target], array_map(static fn (array $row): ?string => $row[$end . '_id'], $this->recommendations()));
    }

    /**
     * A member who loves the source loves the target while the merge runs, and has not committed
     * when the merge moves the source's loves. Once the love commits, the member holds that one
     * love of the target, at the time it was set, and the merge completes.
     */
    public function testAMemberWhoLovesTheTargetWhileTheMergeMovesTheirLoveOfTheSourceEndsWithOneAndTheMergeCompletes(): void
    {
        $source = $this->tagged('HeadHunterz') |> $this->storeArtist(...);
        $target = $this->tagged('Headhunterz') |> $this->storeArtist(...);
        $member = (new Uuid())->toString();
        $this->storeLove($this->observer, $member, $source, '2026-11-01 10:00:00+00');

        $this->writer->beginTransaction();
        $this->storeLove($this->writer, $member, $target, '2026-11-15 12:00:00.5+00');
        $merge = ArtistMergeRace::start($this->schema, 'merge', $source, $target);
        $waiting = BlockedLockWait::await($this->observer, $merge, (int) $this->writer->fetchOne('SELECT pg_backend_pid()'));

        self::assertSame('transactionid', $waiting['waitsOn'], 'The merge waits for the love of the target to commit.');
        self::assertStringStartsWith('UPDATE artist_loves SET artist_id', $this->statementOf($waiting['pid']));
        $this->writer->commit();

        self::assertSame(['merged' => true, 'imagesToDiscard' => []], ArtistImportIdentityRace::finish($merge, $this->observer));
        self::assertSame(
            [[$target, '2026-11-15 12:00:00.5+00']],
            $this->observer->fetchAllNumeric('SELECT artist_id::text, loved_at::text FROM artist_loves WHERE user_id = ?', [$member]),
        );
    }

    private function tagged(string $base): string
    {
        return $base . ' ' . $this->tag;
    }

    private function storeAlbum(): string
    {
        $id = (new Uuid())->toString();
        $this->observer->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (:id, :publicId, :libraryId, 'F-1 Trillion', 'album', now(), now())",
            ['id' => $id, 'publicId' => (new PublicId())->toString(), 'libraryId' => (new Uuid())->toString()],
        );

        return $id;
    }

    private function storeArtist(string $name): string
    {
        $id = (new Uuid())->toString();
        $this->observer->executeStatement(
            'INSERT INTO artists (id, public_id, name, created_at, updated_at) VALUES (:id, :publicId, :name, now(), now())',
            ['id' => $id, 'publicId' => (new PublicId())->toString(), 'name' => $name],
        );

        return $id;
    }

    /** @param list<array{0: string, 1: string, 2: string}> $credits artist ID, role and credited name */
    private function storeSong(string $albumId, array $credits): string
    {
        $id = (new Uuid())->toString();
        $this->observer->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (:id, :publicId, :albumId, 'Song', :path, 1000000, 'audio/flac', now(), now())",
            ['id' => $id, 'publicId' => (new PublicId())->toString(), 'albumId' => $albumId, 'path' => '/music/' . $id . '.flac'],
        );
        foreach ($credits as [$artistId, $role, $creditedName]) {
            $this->insertCredit($this->observer, $artistId, $id, $role, $creditedName);
        }

        return $id;
    }

    /** Stores a member's first play of a song of the artist and returns its ID. */
    private function storePlay(Connection $connection, string $artist): string
    {
        $id = new Uuid()->toString();
        $connection->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, artist_id, play_count, created_at, updated_at) VALUES (?, ?, gen_random_uuid(), 'play', gen_random_uuid(), ?, 1, clock_timestamp(), clock_timestamp())",
            [$id, new PublicId()->toString(), $artist],
        );

        return $id;
    }

    private function insertCredit(Connection $connection, string $artistId, string $songId, string $role, string $creditedName): void
    {
        $connection->executeStatement(
            'INSERT INTO artist_song (id, artist_id, song_id, role, credited_name) VALUES (:id, :artistId, :songId, :role, :creditedName)',
            ['id' => (new Uuid())->toString(), 'artistId' => $artistId, 'songId' => $songId, 'role' => $role, 'creditedName' => $creditedName],
        );
    }

    /**
     * The ends of a recommendation at $end of the artist: from the artist to the album, or from
     * the album to the artist.
     *
     * @param 'source'|'target' $end
     *
     * @return array{string, string, string, string} source type and ID, target type and ID
     */
    private static function ends(string $end, string $artist, string $album): array
    {
        return $end === 'source' ? ['artist', $artist, 'album', $album] : ['album', $album, 'artist', $artist];
    }

    /**
     * Stores a recommendation the user wrote, with a score, position and times of its own.
     *
     * @param array{string, string, string, string} $ends
     */
    private function storeRecommendation(array $ends, string $userId): string
    {
        $id = (new Uuid())->toString();
        $this->observer->executeStatement(
            "INSERT INTO recommendations (id, public_id, user_id, name, source_type, source_id, target_type, target_id, score, position, origin, created_at, updated_at) VALUES (?, ?, ?, 'default', ?, ?, ?, ?, 0.87, 2, 'member', '2026-11-01 10:00:00.123456+00', '2026-11-02 11:30:00.654321+00')",
            [$id, (new PublicId())->toString(), $userId, ...$ends],
        );

        return $id;
    }

    /**
     * Stores a recommendation in the test session's transaction as a member's API write stores
     * one, through the repository's insert that yields to a stored row.
     *
     * @param array{string, string, string, string} $ends
     */
    private function storeMemberRecommendation(array $ends, string $userId): string
    {
        $recommendation = Recommendation::create(...$ends, score: 0.5, userId: Uuid::fromString($userId), origin: RecommendationOrigin::Member);
        self::assertTrue(new RecommendationRepository($this->manager)->insertUnlessStored($recommendation));

        return $recommendation->getId()->toString();
    }

    /** Stores the member's love of the artist, loved at $lovedAt, as a set stores one. */
    private function storeLove(Connection $connection, string $memberId, string $artistId, string $lovedAt): void
    {
        $connection->executeStatement('INSERT INTO artist_loves (artist_id, user_id, loved_at) VALUES (?, ?, ?)', [$artistId, $memberId, $lovedAt]);
    }

    /** @return array<string, array<string, string|null>> every column of each recommendation as text, by ID */
    private function recommendations(): array
    {
        return $this->observer->fetchAllAssociativeIndexed(
            'SELECT id::text, public_id, user_id::text, name, source_type, source_id, target_type, target_id, score::text, position::text, origin, created_at::text, updated_at::text FROM recommendations ORDER BY id',
        );
    }

    /** The statement the session with this process ID runs. */
    private function statementOf(int $pid): string
    {
        return (string) $this->observer->fetchOne('SELECT query FROM pg_stat_activity WHERE pid = ?', [$pid]);
    }

    /** @return list<string> */
    private function artistIds(): array
    {
        return $this->observer->fetchFirstColumn('SELECT id::text FROM artists ORDER BY id') |> (static fn (array $ids): array => array_map(strval(...), $ids));
    }

    /** @return list<array{0: string, 1: string, 2: ?string, 3: string}> song, artist, role and credited name of each song credit */
    private function songCredits(): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row['song_id'], (string) $row['artist_id'], $row['role'] === null ? null : (string) $row['role'], (string) $row['credited_name']],
            $this->observer->fetchAllAssociative('SELECT song_id::text AS song_id, artist_id::text AS artist_id, role, credited_name FROM artist_song ORDER BY song_id, role'),
        );
    }
}
