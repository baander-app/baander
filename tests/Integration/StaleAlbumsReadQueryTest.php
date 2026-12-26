<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Port\StaleAlbumsReadInterface;
use App\Activity\Infrastructure\Doctrine\Query\StaleAlbumsReadQuery;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\FinalSchemaBootstrap;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The albums-not-played query against the migrated PostgreSQL schema: the row source of the
 * Music home's "not played in a while" row, and the plan that reads the member's activities
 * through an index.
 */
final class StaleAlbumsReadQueryTest extends KernelTestCase
{
    private ?string $schema = null;
    private string $searchPath;
    private string $library;

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $this->searchPath = (string) $connection->fetchOne('SHOW search_path');
        $this->schema = 'stale_albums_test_' . (random_bytes(8) |> bin2hex(...));
        $quoted = $connection->quoteIdentifier($this->schema);
        $connection->executeStatement('CREATE SCHEMA ' . $quoted);
        $connection->executeStatement('SET search_path TO ' . $quoted . ', public');
        FinalSchemaBootstrap::bootstrap($connection);
        $this->library = $this->storeLibrary();
    }

    protected function tearDown(): void
    {
        if ($this->schema !== null) {
            $connection = $this->connection();
            $connection->executeStatement('SET search_path TO ' . $this->searchPath);
            $connection->executeStatement('DROP SCHEMA ' . $connection->quoteIdentifier($this->schema) . ' CASCADE');
        }
        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testAnAlbumLastPlayed120DaysAgoWith30PlaysComesBeforeOneWith5AndANewerOneIsAbsent(): void
    {
        $member = $this->storeUser();
        $few = $this->storeAlbum();
        $many = $this->storeAlbum();
        $recent = $this->storeAlbum();
        $this->storePlay($member, $few, 5, '120 days');
        $this->storePlay($member, $many, 30, '120 days');
        $this->storePlay($member, $recent, 80, '10 days');

        $rows = $this->query()->lastPlayedBefore(Uuid::fromString($member), new \DateTimeImmutable('-90 days'), 20);

        self::assertSame([$many, $few], array_map(static fn ($row): string => $row->albumId->toString(), $rows));
        self::assertSame([30, 5], array_map(static fn ($row): int => $row->playCount, $rows));
    }

    public function testSongRowsWithoutAnAlbumAreIgnoredAndAnotherMembersPlaysNeverAppear(): void
    {
        $member = $this->storeUser();
        $other = $this->storeUser();
        $album = $this->storeAlbum();
        $this->storePlay($member, $album, 9, '150 days', withAlbumId: false);
        $this->storePlay($other, $album, 7, '150 days');

        $rows = $this->query()->lastPlayedBefore(Uuid::fromString($member), new \DateTimeImmutable('-90 days'), 20);

        self::assertSame([], $rows);
    }

    public function testThePlanReadsTheMembersActivitiesThroughAnIndex(): void
    {
        $member = $this->storeUser();
        $others = array_map($this->storeUser(...), range(1, 40));
        $albums = array_map($this->storeAlbum(...), range(1, 30));
        $this->storePlay($member, $albums[0], 3, '120 days');
        foreach ($others as $other) {
            foreach ($albums as $album) {
                $this->storePlay($other, $album, 2, '120 days');
            }
        }
        $this->connection()->executeStatement('ANALYZE media_activities');

        $plan = $this->connection()->fetchFirstColumn(
            'EXPLAIN ' . StaleAlbumsReadQuery::SQL,
            ['member' => $member, 'cutoff' => (new \DateTimeImmutable('-90 days'))->format('Y-m-d H:i:s.uP'), 'limit' => 20],
        );

        self::assertMatchesRegularExpression(
            '/Index Scan using uniq_media_activities_user_id_song_id on|Bitmap Index Scan on uniq_media_activities_user_id_song_id/',
            implode("\n", $plan),
        );
    }

    private function query(): StaleAlbumsReadInterface
    {
        return static::getContainer()->get(StaleAlbumsReadInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function storeLibrary(): string
    {
        $id = (new Uuid())->toString();
        $slug = 'stale-albums-' . (random_bytes(4) |> bin2hex(...));
        $this->connection()->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at) VALUES (?, ?, 'Library', ?, ?, 'music', clock_timestamp(), clock_timestamp())",
            [$id, (new PublicId())->toString(), $slug, '/' . $slug],
        );

        return $id;
    }

    private function storeAlbum(mixed $unused = null): string
    {
        $id = (new Uuid())->toString();
        $this->connection()->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'Album', 'album', clock_timestamp(), clock_timestamp())",
            [$id, (new PublicId())->toString(), $this->library],
        );

        return $id;
    }

    private function storeUser(mixed $unused = null): string
    {
        $id = (new Uuid())->toString();
        $this->connection()->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Listener', ?, 'hash', clock_timestamp(), clock_timestamp())",
            [$id, (new PublicId())->toString(), 'listener-' . $id . '@baander.app'],
        );

        return $id;
    }

    /** Stores the member's play row of a new song on the album; `$ago` is how long before now it was last played. */
    private function storePlay(string $member, string $album, int $plays, string $ago, bool $withAlbumId = true): void
    {
        $song = (new Uuid())->toString();
        $this->connection()->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, 'Song', ?, 1000000, 'audio/flac', clock_timestamp(), clock_timestamp())",
            [$song, (new PublicId())->toString(), $album, '/music/' . $song . '.flac'],
        );
        $this->connection()->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, album_id, play_count, last_played_at, created_at, updated_at) VALUES (?, ?, ?, 'play', ?, ?, ?, clock_timestamp() - ?::interval, clock_timestamp(), clock_timestamp())",
            [(new Uuid())->toString(), (new PublicId())->toString(), $member, $song, $withAlbumId ? $album : null, $plays, $ago],
        );
    }
}
