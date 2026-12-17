<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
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
 * Play history as the former release stored love, on disposable PostgreSQL: every loved play row
 * whose song or movie exists becomes a love, at the latest change among the member's loved rows of
 * that item; the rows that held only a love leave play history, a movie row typed as a love that
 * was played becomes a play, and media_activities loses its love column. The move publishes no
 * live change, and the migration reports how many favorites it kept and dropped.
 */
final class LoveFromPlayHistoryMigrationTest extends TestCase
{
    private const string MIGRATION = 'Version20261217130000';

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
        $this->schema = 'love_from_play_history_' . (random_bytes(8) |> bin2hex(...));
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

    public function testEveryLovedRowWhoseItemExistsBecomesALoveAndPlayHistoryKeepsOnlyItsPlays(): void
    {
        $album = $this->insert('albums', ['library_id' => $this->library, 'title' => 'Album', 'type' => 'album']);
        $song = $this->insert('songs', ['album_id' => $album, 'title' => 'Loved twice', 'path' => '/media/loved.flac', 'size' => 1000, 'mime_type' => 'audio/flac']);
        $unloved = $this->insert('songs', ['album_id' => $album, 'title' => 'Only played', 'path' => '/media/played.flac', 'size' => 1000, 'mime_type' => 'audio/flac']);
        $lovedOnly = $this->insert('movies', ['library_id' => $this->library, 'title' => 'Loved, never played']);
        $lovedThenPlayed = $this->insert('movies', ['library_id' => $this->library, 'title' => 'Loved, then played']);
        $unlovedOnly = $this->insert('movies', ['library_id' => $this->library, 'title' => 'Loved, then unloved']);
        $older = $this->activity('play', song: $song, love: true, plays: 2, updatedAt: '2026-11-01 10:00:00.123456+00');
        $newer = $this->activity('play', song: $song, love: true, plays: 5, updatedAt: '2026-11-05 08:30:00.654321+00');
        $control = $this->activity('play', song: $unloved, love: false, plays: 1, updatedAt: '2026-11-06 12:00:00+00');
        $this->activity('love', movie: $lovedOnly, love: true, plays: null, updatedAt: '2026-11-02 21:15:00.000001+00');
        $played = $this->activity('love', movie: $lovedThenPlayed, love: true, plays: 3, updatedAt: '2026-11-03 19:45:30.5+00');
        $this->activity('love', movie: $unlovedOnly, love: false, plays: null, updatedAt: '2026-11-04 07:00:00+00');
        $songGone = $this->activity('play', love: true, plays: 4, updatedAt: '2026-11-07 09:00:00+00');
        $this->activity('love', love: true, plays: null, updatedAt: '2026-11-08 09:00:00+00');
        $historyBefore = $this->history([$older, $newer, $control, $played, $songGone]);
        $lastChange = (int) $this->connection->fetchOne('SELECT coalesce(max(id), 0) FROM query_change_inbox');

        $reported = $this->migrate();

        self::assertSame([[$song, $this->member, '2026-11-05 08:30:00.654321+00']], $this->connection->fetchAllNumeric('SELECT song_id, user_id, loved_at FROM song_loves'));
        self::assertSame(
            [[$lovedOnly, $this->member, '2026-11-02 21:15:00.000001+00'], [$lovedThenPlayed, $this->member, '2026-11-03 19:45:30.5+00']],
            $this->connection->fetchAllNumeric('SELECT movie_id, user_id, loved_at FROM movie_loves ORDER BY loved_at'),
        );
        $historyBefore[$played][1] = 'play';
        self::assertSame($historyBefore, $this->history([$older, $newer, $control, $played, $songGone]));
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT count(*) FROM media_activities'));
        self::assertFalse($this->connection->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'media_activities' AND column_name = 'love')",
        ));
        self::assertSame([], $this->changesAfter($lastChange), 'The move publishes no live change.');
        self::assertSame([
            'Play history favorites kept: 1 song, 2 movies',
            'Play history favorites dropped because their song or movie no longer exists: 2',
        ], $reported);

        // The capture triggers are back: a later write publishes again.
        $this->connection->executeStatement(
            'UPDATE media_activities SET play_count = play_count + 1 WHERE id = ?',
            [$control],
        );
        $this->connection->executeStatement(
            "INSERT INTO movie_loves (movie_id, user_id, loved_at) VALUES (?, ?, '2026-12-01 10:00:00+00')",
            [$unlovedOnly, $this->member],
        );
        self::assertSame(
            [['activity', 'user', $this->member], ['admin-metadata', 'admin', '*'], ['recommendations', 'user', $this->member]],
            $this->changesAfter($lastChange),
        );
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

    /**
     * Stores one of the member's activity rows as the former release did. A row of a deleted song
     * or movie names neither: the foreign keys set both to NULL.
     */
    private function activity(string $type, ?string $song = null, ?string $movie = null, bool $love = false, ?int $plays = null, string $updatedAt = '2026-11-01 00:00:00+00'): string
    {
        return $this->insert('media_activities', [
            'user_id' => $this->member,
            'activity_type' => $type,
            'song_id' => $song,
            'movie_id' => $movie,
            'play_count' => $plays,
            'love' => $love ? 'true' : 'false',
            'last_played_at' => $plays === null ? null : '2026-10-30 20:00:00.25+00',
            'last_platform' => $plays === null ? null : 'web',
            'last_player' => $plays === null ? null : 'Firefox',
            'created_at' => '2026-10-01 12:00:00+00',
            'updated_at' => $updatedAt,
        ]);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, list<mixed>> each row's ID, type, song, movie, play count, last play, platform, player and change time, by ID
     */
    private function history(array $ids): array
    {
        $rows = $this->connection->fetchAllNumeric(
            'SELECT id, activity_type, song_id, movie_id, play_count, last_played_at, last_platform, last_player, created_at, updated_at FROM media_activities WHERE id IN (?) ORDER BY id',
            [$ids],
            [ArrayParameterType::STRING],
        );

        return array_column($rows, null, 0);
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
        $this->connection->insert($table, ['id' => $id, 'public_id' => (new PublicId())->toString(), ...$columns, ...($table === 'media_activities' ? [] : ['created_at' => '2026-10-01 12:00:00+00', 'updated_at' => '2026-10-01 12:00:00+00'])]);

        return $id;
    }
}
