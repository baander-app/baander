<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261226125000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The migration to one play row per member and song, run on a copy of the play table in a
 * disposable schema, which first gets back the indexes from before it.
 */
final class PlayRowMigrationTest extends TestCase
{
    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'play_rows_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement("SET TIME ZONE 'UTC'");
        ArtistImportIdentityRace::copyTableWithoutPgroonga($this->connection, 'media_activities');
        $this->migrate('down');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testTheRowsOfAMemberAndSongBecomeTheOldestWithTheCountsAddedAndTheLatestPlay(): void
    {
        [$member, $other, $song, $otherSong] = $this->ids(4);
        $this->play($member, $song, 3, playedAt: '2026-11-04 07:00:00', player: 'Baander', createdAt: '2026-11-02');
        $oldest = $this->play($member, $song, 2, playedAt: '2026-11-03 07:00:00', player: 'Firefox', createdAt: '2026-11-01');
        $this->play($member, $song, 1, playedAt: null, player: null, createdAt: '2026-11-03');
        $single = $this->play($member, $otherSong, 4, playedAt: '2026-11-05 07:00:00', player: 'Firefox', createdAt: '2026-11-01');
        $others = $this->play($other, $song, 5, playedAt: '2026-11-06 07:00:00', player: 'Firefox', createdAt: '2026-11-01');

        $this->migrate('up');

        self::assertEqualsCanonicalizing(
            [
                [$oldest, $member, $song, 6, '2026-11-04 07:00:00+00', 'Baander', '2026-11-03 00:00:00+00'],
                [$single, $member, $otherSong, 4, '2026-11-05 07:00:00+00', 'Firefox', '2026-11-01 00:00:00+00'],
                [$others, $other, $song, 5, '2026-11-06 07:00:00+00', 'Firefox', '2026-11-01 00:00:00+00'],
            ],
            $this->rows(),
        );
    }

    /** A film's play names no song, and a deleted song's play lost its own. */
    public function testRowsWithoutASongStay(): void
    {
        [$member] = $this->ids(1);
        $this->play($member, null, 1, playedAt: '2026-11-04 07:00:00', player: null, createdAt: '2026-11-01');
        $this->play($member, null, 2, playedAt: '2026-11-05 07:00:00', player: null, createdAt: '2026-11-02');
        $before = $this->rows();

        $this->migrate('up');

        self::assertCount(2, $before);
        self::assertSame($before, $this->rows());
    }

    public function testASecondRowOfAMemberAndSongIsRefused(): void
    {
        [$member, $song] = $this->ids(2);
        $this->migrate('up');
        $this->play($member, $song, 1, playedAt: null, player: null, createdAt: '2026-11-01');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('uniq_media_activities_user_id_song_id');

        $this->play($member, $song, 1, playedAt: null, player: null, createdAt: '2026-11-02');
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261226125000.php';
        $migration = new Version20261226125000($this->connection, new NullLogger());
        $migration->$direction(new Schema());
        $this->connection->transactional(static function (Connection $connection) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement());
            }
        });
    }

    /** @return list<string> */
    private function ids(int $count): array
    {
        return array_map(static fn (): string => (new Uuid())->toString(), range(1, $count));
    }

    private function play(string $member, ?string $song, int $count, ?string $playedAt, ?string $player, string $createdAt): string
    {
        [$id] = $this->ids(1);
        $this->connection->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, play_count, last_played_at, last_player, created_at, updated_at) VALUES (?, ?, ?, 'play', ?, ?, ?, ?, ?, ?)",
            [$id, (new PublicId())->toString(), $member, $song, $count, $playedAt, $player, $createdAt, $createdAt],
        );

        return $id;
    }

    /** @return list<array{string, string, ?string, int, ?string, ?string, string}> */
    private function rows(): array
    {
        return $this->connection->fetchAllNumeric('SELECT id, user_id, song_id, play_count, last_played_at, last_player, updated_at FROM media_activities ORDER BY id');
    }
}
