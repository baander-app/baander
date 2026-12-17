<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Favorites as the former release stored them, on disposable PostgreSQL: every favorite whose
 * song, album or artist exists becomes a love of that item, matched by public ID, at the earlier
 * of its creation and a love the member already holds; a favorite of an item that no longer exists
 * is dropped and counted, and user_favorites is gone. The members whose loves changed are told so.
 */
final class FavoritesToLoveMigrationTest extends TestCase
{
    private const string MIGRATION = 'Version20261217170000';

    private Connection $connection;
    private string $schema;
    private string $library;
    private string $member;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $this->schema = 'favorites_to_love_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        self::assertStringStartsWith('18.', (string) $this->connection->fetchOne('SHOW server_version'));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement("SET TIME ZONE 'UTC'");
        $files = glob(dirname(__DIR__, 2) . '/migrations/Version*.php') ?: [];
        sort($files, SORT_STRING);
        $this->connection->transactional(function () use ($files): void {
            foreach ($files as $file) {
                $version = basename($file, '.php');
                if (strcmp($version, self::MIGRATION) >= 0) {
                    continue;
                }
                require_once $file;
                $class = 'DoctrineMigrations\\' . $version;
                $migration = new $class($this->connection, new NullLogger());
                self::assertInstanceOf(AbstractMigration::class, $migration);
                $migration->up(new Schema());
                $this->execute($migration);
            }
        });
        $this->library = $this->insert('libraries', ['slug' => 'library-' . $this->schema, 'name' => 'Library', 'path' => '/media/' . $this->schema, 'type' => 'music', 'sort_order' => 0]);
        $this->member = $this->insert('users', ['name' => 'Listener', 'email' => $this->schema . '@baander.app', 'password' => 'unused']);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testEveryFavoriteWhoseItemExistsBecomesALoveAtTheEarliestTimeKnown(): void
    {
        $album = $this->insert('albums', ['library_id' => $this->library, 'title' => 'Album', 'type' => 'album']);
        $artist = $this->insert('artists', ['name' => 'Artist']);
        $lovedLater = $this->insert('songs', ['album_id' => $album, 'title' => 'Loved after the favorite', 'path' => '/media/later.flac', 'size' => 1000, 'mime_type' => 'audio/flac']);
        $lovedEarlier = $this->insert('songs', ['album_id' => $album, 'title' => 'Loved before the favorite', 'path' => '/media/earlier.flac', 'size' => 1000, 'mime_type' => 'audio/flac']);
        $this->love('song', $lovedLater, '2026-11-05 08:30:00.654321+00');
        $this->love('song', $lovedEarlier, '2026-11-02 21:15:00.000001+00');
        $this->favorite('song', $this->publicIdOf('songs', $lovedLater), '2026-11-01 10:00:00.123456+00');
        $this->favorite('song', $this->publicIdOf('songs', $lovedEarlier), '2026-11-09 07:00:00+00');
        $this->favorite('album', $this->publicIdOf('albums', $album), '2026-11-03 19:45:30.5+00');
        $this->favorite('artist', $this->publicIdOf('artists', $artist), '2026-11-04 12:00:00.25+00');
        // The song this favorite named was deleted before the upgrade: no foreign key removed it.
        $this->favorite('song', (new PublicId())->toString(), '2026-11-06 09:00:00+00');
        $lastChange = (int) $this->connection->fetchOne('SELECT coalesce(max(id), 0) FROM query_change_inbox');

        $reported = $this->migrate();

        self::assertSame(
            [[$lovedLater, $this->member, '2026-11-01 10:00:00.123456+00'], [$lovedEarlier, $this->member, '2026-11-02 21:15:00.000001+00']],
            $this->connection->fetchAllNumeric('SELECT song_id, user_id, loved_at FROM song_loves ORDER BY loved_at'),
        );
        self::assertSame([[$album, $this->member, '2026-11-03 19:45:30.5+00']], $this->connection->fetchAllNumeric('SELECT album_id, user_id, loved_at FROM album_loves'));
        self::assertSame([[$artist, $this->member, '2026-11-04 12:00:00.25+00']], $this->connection->fetchAllNumeric('SELECT artist_id, user_id, loved_at FROM artist_loves'));
        self::assertSame([], $this->connection->fetchAllNumeric('SELECT movie_id FROM movie_loves'));
        self::assertNull($this->connection->fetchOne("SELECT to_regclass('user_favorites')"));
        self::assertSame([
            'Favorites kept: 2 songs, 1 album, 1 artist',
            'Favorites dropped because their song, album or artist no longer exists: 1',
        ], $reported);
        self::assertSame([['activity', 'user', $this->member]], $this->changesAfter($lastChange));
    }

    public function testWithoutFavoritesTheTableGoesAndNothingIsKept(): void
    {
        $reported = $this->migrate();

        self::assertNull($this->connection->fetchOne("SELECT to_regclass('user_favorites')"));
        self::assertSame([
            'Favorites kept: 0 songs, 0 albums, 0 artists',
            'Favorites dropped because their song, album or artist no longer exists: 0',
        ], $reported);
    }

    public function testADryRunReportsNothing(): void
    {
        $log = new TestHandler();

        // A dry run calls postUp without executing the statements that create the counts.
        $this->migration(new Logger('migration', [$log]))->postUp(new Schema());

        self::assertSame([], $log->getRecords());
    }

    public function testDowngradingIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $this->migration(new NullLogger())->down(new Schema());
    }

    /**
     * Runs the migration in one transaction and calls postUp before the commit, as Doctrine
     * Migrations does.
     *
     * @return list<string> what the migration reported
     */
    private function migrate(): array
    {
        $log = new TestHandler();
        $migration = $this->migration(new Logger('migration', [$log]));
        $migration->up(new Schema());
        $this->connection->transactional(function () use ($migration): void {
            $this->execute($migration);
            $migration->postUp(new Schema());
        });

        return array_map(static fn (LogRecord $record): string => $record->message, $log->getRecords());
    }

    private function migration(LoggerInterface $logger): AbstractMigration
    {
        require_once dirname(__DIR__, 2) . '/migrations/' . self::MIGRATION . '.php';
        $class = 'DoctrineMigrations\\' . self::MIGRATION;
        $migration = new $class($this->connection, $logger);
        self::assertInstanceOf(AbstractMigration::class, $migration);

        return $migration;
    }

    /** Runs the planned statements; extensions are provisioned in the public schema. */
    private function execute(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            if (preg_match('/\ACREATE EXTENSION\b/i', $query->getStatement() |> ltrim(...)) === 1) {
                continue;
            }
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /** Stores one of the member's favorites as the former release did. */
    private function favorite(string $type, string $publicId, string $createdAt): void
    {
        $this->insert('user_favorites', ['user_id' => $this->member, 'entity_type' => $type, 'entity_public_id' => $publicId, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    private function love(string $kind, string $item, string $lovedAt): void
    {
        $this->connection->insert($kind . '_loves', [$kind . '_id' => $item, 'user_id' => $this->member, 'loved_at' => $lovedAt]);
    }

    private function publicIdOf(string $table, string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT public_id FROM ' . $table . ' WHERE id = ?', [$id]);
    }

    /** @return list<list<mixed>> the family and scope of each distinct change published after the change $id */
    private function changesAfter(int $id): array
    {
        return $this->connection->fetchAllNumeric(
            'SELECT DISTINCT family, scope_kind, scope_id FROM query_change_inbox WHERE id > ? ORDER BY family, scope_kind, scope_id',
            [$id],
        );
    }

    /** @param array<string, mixed> $columns */
    private function insert(string $table, array $columns): string
    {
        $id = Uuid::v7()->toString();
        $this->connection->insert($table, ['id' => $id, 'public_id' => (new PublicId())->toString(), 'created_at' => '2026-10-01 12:00:00+00', 'updated_at' => '2026-10-01 12:00:00+00', ...$columns]);

        return $id;
    }
}
