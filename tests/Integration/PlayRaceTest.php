<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Activity\PlayRace;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A member has one play row per song, uniq_media_activities_user_id_song_id. A play locks that row
 * FOR UPDATE, reads it and writes its count back, and a first play inserts the row with ON CONFLICT
 * DO NOTHING and starts again when another session's row holds the key. Under READ COMMITTED both
 * wait for the session that holds the row and then read what it committed, so no count is written
 * from one read before the wait.
 *
 * A first play's foreign keys take FOR KEY SHARE on the song, the album, the artist and the member.
 * That passes the FOR NO KEY UPDATE of a scan or an import and waits for a deletion.
 *
 * Each test holds the competing change uncommitted in the test session while a child process
 * records a play, waits until the child waits for that session, then lets it end. The tables copy
 * the migrated ones without their PGroonga indexes or triggers.
 */
final class PlayRaceTest extends TestCase
{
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
        $this->schema = 'play_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // A waiting lock or insert sees the competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        PlayRace::copyTables($this->observer);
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

    public function testTwoPlaysOfASongAtOnceBothCount(): void
    {
        $row = $this->played(count: 5);
        $this->writer->beginTransaction();
        self::assertSame(6, $this->record());

        $play = $this->start();
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['plays' => 7], $this->finish($play));
        self::assertSame([[$row, 7]], $this->plays());
    }

    /** The client sends a play again when its answer was lost, which the first request may not have finished yet. */
    #[TestWith([5], 'a song with plays')]
    #[TestWith([0], 'the first play of a song')]
    public function testAPlaySentTwiceAtOnceCountsOnce(int $earlier): void
    {
        if ($earlier > 0) {
            $this->played(count: $earlier);
        }
        $id = (new Uuid())->toString();
        $this->writer->beginTransaction();
        self::assertSame($earlier + 1, $this->record($id));

        $again = $this->start(id: $id);
        $this->awaitWriter($again);
        $this->writer->commit();

        self::assertSame(['plays' => $earlier + 1], $this->finish($again));
        self::assertSame([$earlier + 1], array_column($this->plays(), 1));
        self::assertSame(['plays' => $earlier + 2], $this->start(id: (new Uuid())->toString()) |> $this->finish(...), 'Another play of the song counts.');
    }

    /** A worker's entity manager still holds the row from an earlier play in the same request. */
    public function testAPlayReadsTheCountAgainWhenItsManagerHoldsTheRow(): void
    {
        $this->played(count: 5);
        $manager = ArtistImportIdentityRace::entityManager($this->writer);
        $play = ['member' => $this->member, 'song' => $this->seed['kept']];
        self::assertSame(6, PlayRace::record($manager, $play));
        self::assertSame(['plays' => 7], $this->start() |> $this->finish(...));

        self::assertSame(8, PlayRace::record($manager, $play));
        self::assertSame([8], array_column($this->plays(), 1));
    }

    public function testTwoFirstPlaysAtOnceLeaveOneRowThatCountsBoth(): void
    {
        $this->writer->beginTransaction();
        self::assertSame(1, $this->record());
        $row = $this->writer->fetchOne('SELECT id FROM media_activities WHERE user_id = ?', [$this->member]);

        $play = $this->start();
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['plays' => 2], $this->finish($play));
        self::assertSame([[(string) $row, 2]], $this->plays());
    }

    public function testAFirstPlayThatWaitedForOneThatRolledBackStoresItsOwnRow(): void
    {
        $this->writer->beginTransaction();
        self::assertSame(1, $this->record());

        $play = $this->start();
        $this->awaitWriter($play);
        $this->writer->rollBack();

        self::assertSame(['plays' => 1], $this->finish($play));
        self::assertSame([1], array_column($this->plays(), 1));
    }

    /** A scan or an import holds the song in this mode while it writes it. */
    public function testAFirstPlayDoesNotWaitForAWriterOfTheSong(): void
    {
        $this->writer->beginTransaction();
        $this->writer->executeQuery('SELECT id FROM songs WHERE id = ? FOR NO KEY UPDATE', [$this->seed['kept']])->free();

        self::assertSame(['plays' => 1], $this->start() |> $this->finish(...));
        self::assertTrue($this->writer->isTransactionActive());
    }

    public function testAFirstPlayOfASongDeletedMeanwhileIsRefused(): void
    {
        $this->writer->beginTransaction();
        $this->writer->executeStatement('DELETE FROM songs WHERE id = ?', [$this->seed['kept']]);

        $play = $this->start();
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['notFound' => true], $this->finish($play));
        self::assertSame([], $this->plays());
    }

    /** The deletion clears the song of the member's row, which the play waited for and no longer finds. */
    public function testALaterPlayOfASongDeletedMeanwhileIsRefusedAndTheCountStays(): void
    {
        $row = $this->played(count: 5);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('DELETE FROM songs WHERE id = ?', [$this->seed['kept']]);

        $play = $this->start();
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['notFound' => true], $this->finish($play));
        self::assertSame([[$row, 5]], $this->plays());
    }

    /** The album and song rows change as an album merge that moves the song leaves them. */
    public function testAFirstPlayThatNamesAnAlbumMergedMeanwhileTakesTheSongsAlbum(): void
    {
        $this->writer->beginTransaction();
        $this->writer->executeStatement('UPDATE songs SET album_id = ? WHERE id = ?', [$this->seed['target'], $this->seed['moved']]);
        $this->writer->executeStatement('DELETE FROM albums WHERE id = ?', [$this->seed['source']]);

        $play = $this->start(song: $this->seed['moved'], album: $this->seed['source']);
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['plays' => 1], $this->finish($play));
        self::assertSame($this->seed['target'], $this->column('album_id'));
    }

    public function testAFirstPlayThatNamesAnArtistDeletedMeanwhileIsStoredWithoutOne(): void
    {
        $artist = $this->artist('Headhunterz');
        $this->writer->beginTransaction();
        $this->writer->executeStatement('DELETE FROM artists WHERE id = ?', [$artist]);

        $play = $this->start(artist: $artist);
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['plays' => 1], $this->finish($play));
        self::assertNull($this->column('artist_id'));
    }

    /** The artist rows change as an artist merge leaves them. */
    public function testAPlayThatWaitedForAnArtistMergeKeepsTheSurvivingArtist(): void
    {
        $source = $this->artist('HeadHunterz');
        $target = $this->artist('Headhunterz');
        $row = $this->played(count: 5);
        $this->observer->executeStatement('UPDATE media_activities SET artist_id = ? WHERE id = ?', [$source, $row]);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('UPDATE media_activities SET artist_id = ? WHERE artist_id = ?', [$target, $source]);
        $this->writer->executeStatement('DELETE FROM artists WHERE id = ?', [$source]);

        $play = $this->start(artist: $source);
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['plays' => 6], $this->finish($play));
        self::assertSame([[$row, 6]], $this->plays());
        self::assertSame($target, $this->column('artist_id'));
    }

    public function testAFirstPlayOfAMemberWhoseAccountIsDeletedMeanwhileIsRefused(): void
    {
        $this->writer->beginTransaction();
        $this->writer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member]);

        $play = $this->start();
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['memberGone' => true], $this->finish($play));
        self::assertSame([], $this->plays());
    }

    public function testALaterPlayOfAMemberWhoseAccountIsDeletedMeanwhileIsRefused(): void
    {
        $this->played(count: 5);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member]);

        $play = $this->start();
        $this->awaitWriter($play);
        $this->writer->commit();

        self::assertSame(['memberGone' => true], $this->finish($play));
        self::assertSame([], $this->plays());
    }

    /** Stores the member's row of the kept song; returns its ID. */
    private function played(int $count): string
    {
        return AlbumMergeRace::play($this->observer, $this->member, $this->seed['kept'], $this->seed['target'], count: $count);
    }

    /** Records a play of the kept song in the test session's transaction. */
    private function record(?string $id = null): int
    {
        return PlayRace::record(
            ArtistImportIdentityRace::entityManager($this->writer),
            array_filter(['member' => $this->member, 'song' => $this->seed['kept'], 'id' => $id]),
        );
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(?string $song = null, ?string $album = null, ?string $artist = null, ?string $id = null): array
    {
        $child = PlayRace::start($this->schema, array_filter([
            'member' => $this->member,
            'song' => $song ?? $this->seed['kept'],
            'album' => $album,
            'artist' => $artist,
            'id' => $id,
        ]));
        $this->children[] = $child;

        return $child;
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    private function awaitWriter(array $child): void
    {
        BlockedLockWait::await($this->observer, $child, $this->writerPid);
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $this->children = array_values(array_filter($this->children, static fn (array $running): bool => $running['application'] !== $child['application']));

        return ArtistImportIdentityRace::finish($child, $this->observer);
    }

    private function artist(string $name): string
    {
        $id = (new Uuid())->toString();
        $this->observer->executeStatement(
            'INSERT INTO artists (id, public_id, name, created_at, updated_at) VALUES (?, ?, ?, now(), now())',
            [$id, (new PublicId())->toString(), $name . ' ' . $this->tag],
        );

        return $id;
    }

    /** @return list<array{string, int}> the ID and count of each of the member's rows, oldest first */
    private function plays(): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], (int) $row[1]],
            $this->observer->fetchAllNumeric('SELECT id, play_count FROM media_activities WHERE user_id = ? ORDER BY created_at, id', [$this->member]),
        );
    }

    /** @param 'album_id'|'artist_id' $column of the member's one row */
    private function column(string $column): ?string
    {
        $values = $this->observer->fetchFirstColumn("SELECT {$column} FROM media_activities WHERE user_id = ?", [$this->member]);
        self::assertCount(1, $values);

        return $values[0];
    }
}
