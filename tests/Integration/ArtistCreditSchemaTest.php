<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A song or album credit stores the name the artist was credited under, which the live-update
 * capture treats like the credit's other columns, and an artist MusicBrainz ID belongs to one artist.
 */
final class ArtistCreditSchemaTest extends TestCase
{
    private const array TABLES = ['libraries', 'albums', 'songs', 'artists', 'artist_song', 'artist_album', 'query_change_inbox'];
    private const string MBID = '3d5c3a1e-7f1b-4f3c-9a59-5b3b5e1d2c10';

    private Connection $connection;
    private string $schema;
    private Uuid $libraryId;
    private Uuid $albumId;
    private Uuid $songId;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
        $this->connection = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url));
        $this->schema = 'artist_credit_schema_' . (random_bytes(8) |> bin2hex(...));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement("SET TIME ZONE 'UTC'");
        FixtureTables::copy($this->connection, self::TABLES);
        FixtureTables::copyTriggers($this->connection, self::TABLES, 'query_capture_%');
        $this->seedCatalog();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    /** @param string $violated the violated constraint, %s standing for the table */
    #[DataProvider('missingNames')]
    public function testACreditWithoutACreditedNameIsRefused(?string $name, string $state, string $violated): void
    {
        $artist = $this->artist('Headhunterz');

        foreach (['artist_song' => ['song_id', $this->songId], 'artist_album' => ['album_id', $this->albumId]] as $table => [$column, $target]) {
            $this->assertViolates($state, sprintf($violated, $table), fn () => $this->credit($table, $column, $target, $artist, 'primary', $name));
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT (SELECT count(*) FROM artist_song) + (SELECT count(*) FROM artist_album)'));
    }

    /** @return iterable<string, array{string|null, string, string}> */
    public static function missingNames(): iterable
    {
        yield 'empty' => ['', '23514', 'chk_%s_credited_name_not_blank'];
        yield 'spaces only' => ['   ', '23514', 'chk_%s_credited_name_not_blank'];
        yield 'none' => [null, '23502', 'column "credited_name" of relation "%s"'];
    }

    public function testTwoArtistsCannotHoldTheSameMusicbrainzId(): void
    {
        $this->artist('Headhunterz', self::MBID);

        $this->assertViolates('23505', 'uniq_artists_mbid', fn () => $this->artist('HeadHunterz', self::MBID));

        self::assertSame(['Headhunterz'], $this->connection->fetchFirstColumn('SELECT name FROM artists WHERE mbid = ?', [self::MBID]));
    }

    public function testArtistsWithoutAMusicbrainzIdCanShareTheirName(): void
    {
        $first = $this->artist('Headhunterz');
        $second = $this->artist('Headhunterz');

        self::assertEqualsCanonicalizing(
            [$first->toString(), $second->toString()],
            $this->connection->fetchFirstColumn("SELECT id::text FROM artists WHERE name = 'Headhunterz' AND mbid IS NULL"),
        );
    }

    #[DataProvider('creditTables')]
    public function testChangingOnlyTheCreditedNamePublishesALiveUpdate(string $table, string $column): void
    {
        $target = $column === 'song_id' ? $this->songId : $this->albumId;
        $credit = $this->credit($table, $column, $target, $this->artist('Headhunterz'), 'primary', 'Headhunterz');
        $before = $this->lastLiveChange();

        $this->connection->executeStatement("UPDATE {$table} SET credited_name = 'HeadHunterz' WHERE id = ?", [$credit->toString()]);

        self::assertSame([
            ['admin-metadata', 'admin', '*'],
            ['catalog', 'library', $this->libraryId->toString()],
            ['libraries', 'library', $this->libraryId->toString()],
        ], $this->liveChangesAfter($before));
    }

    /** @return iterable<string, array{string, string}> */
    public static function creditTables(): iterable
    {
        yield 'song credit' => ['artist_song', 'song_id'];
        yield 'album credit' => ['artist_album', 'album_id'];
    }

    private function seedCatalog(): void
    {
        $this->libraryId = Uuid::generate();
        $this->albumId = Uuid::generate();
        $this->songId = Uuid::generate();
        $this->connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at) VALUES (?, ?, 'Credited names', 'credited-names', '/credited-names', 'music', clock_timestamp(), clock_timestamp())",
            [$this->libraryId->toString(), (new PublicId())->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'Rescue Me', 'album', clock_timestamp(), clock_timestamp())",
            [$this->albumId->toString(), (new PublicId())->toString(), $this->libraryId->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, 'Rescue Me', '/credited-names/rescue-me.flac', 1, 'audio/flac', clock_timestamp(), clock_timestamp())",
            [$this->songId->toString(), (new PublicId())->toString(), $this->albumId->toString()],
        );
    }

    private function artist(string $name, ?string $mbid = null): Uuid
    {
        $id = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO artists (id, public_id, name, mbid, created_at, updated_at) VALUES (?, ?, ?, ?, clock_timestamp(), clock_timestamp())',
            [$id->toString(), (new PublicId())->toString(), $name, $mbid],
        );

        return $id;
    }

    private function credit(string $table, string $column, Uuid $target, Uuid $artist, string $role, ?string $creditedName): Uuid
    {
        $id = Uuid::generate();
        $this->connection->executeStatement(
            "INSERT INTO {$table} (id, artist_id, {$column}, role, credited_name) VALUES (?, ?, ?, ?, ?)",
            [$id->toString(), $artist->toString(), $target->toString(), $role, $creditedName],
        );

        return $id;
    }

    private function lastLiveChange(): int
    {
        return (int) $this->connection->fetchOne('SELECT coalesce(max(id), 0) FROM query_change_inbox');
    }

    /** @return list<array{string, string, string}> family, scope kind and scope of each change recorded after $id */
    private function liveChangesAfter(int $id): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row['family'], (string) $row['scope_kind'], (string) $row['scope_id']],
            $this->connection->fetchAllAssociative(
                'SELECT family, scope_kind, scope_id FROM query_change_inbox WHERE id > ? ORDER BY family COLLATE "C", scope_kind COLLATE "C", scope_id COLLATE "C"',
                [$id],
            ),
        );
    }

    private function assertViolates(string $state, string $object, \Closure $write): void
    {
        try {
            $write();
        } catch (DriverException $error) {
            self::assertSame($state, $error->getSQLState());
            self::assertStringContainsString($object, $error->getMessage());
            return;
        }
        self::fail('The write satisfied ' . $object . '.');
    }
}
