<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveUpdates;

use App\Tests\Support\FixtureSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A capture trigger that runs once per statement has to reach whom query_live_capture_row() would reach with each row of
 * the statement. The comparison runs in one transaction that is rolled back, so the shared fixture schema stays as built.
 */
final class StatementCaptureTest extends TestCase
{
    /** The statement triggers whose audiences are those of their rows, by table. */
    private const array EVENTS = [
        'album_match_states' => ['delete'],
        'artist_album' => ['insert', 'update', 'delete'],
        'artist_song' => ['insert', 'update', 'delete'],
        'genre_song' => ['update'],
        'media_activities' => ['insert', 'update', 'delete'],
        'podcast_episodes' => ['insert', 'update', 'delete'],
        'podcast_shows' => ['delete'],
        'recommendations' => ['update'],
        'songs' => ['insert', 'update'],
    ];

    /** How many rows of each kind the fixture has. Random statements name them by number, also when they are gone. */
    private const array ITEMS = ['album' => 6, 'artist' => 5, 'genre' => 2, 'image' => 2, 'library' => 3, 'movie' => 2, 'show' => 2, 'song' => 14, 'user' => 7];

    private const string STAMPS = "'2026-12-30 12:00:00+00', '2026-12-30 12:00:00+00'";

    private Connection $connection;
    private Randomizer $random;
    private int $last = 1000;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->connection->executeStatement('SET search_path TO ' . FixtureSchema::take('live_capture') . ', public');
        $this->connection->beginTransaction();
        $this->random = new Randomizer(new Mt19937(20270101));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->rollBack();
            $this->connection->close();
        }
    }

    public function testAStatementReachesEveryoneThatItsRowsReachOneByOne(): void
    {
        $this->fill();
        $statements = array_map(fn (): string => $this->statement(), range(1, 240));
        $together = $this->recorded($statements);
        $this->captureRowByRow();
        $apart = $this->recorded($statements);

        foreach ($statements as $place => $statement) {
            self::assertSame(array_keys($apart[$place]), array_keys($together[$place]), $statement);
            // The rest deletes what has a row trigger, or fires the triggers of two tables.
            if (preg_match('/^(INSERT|UPDATE|DELETE FROM (album_match_states|artist_album|artist_song|media_activities)) /', $statement) === 1) {
                self::assertSame([], array_filter($together[$place], static fn (int $times): bool => $times !== 1), $statement);
            }
        }
        $reaching = array_filter($together);
        self::assertGreaterThan(150, count($reaching), 'Most statements have to reach someone, or the comparison shows little.');
    }

    public function testAStatementWithManyRowsRecordsEachReaderOnce(): void
    {
        $this->fill();
        // More rows than are compared as jsonb.
        $this->connection->executeStatement(sprintf(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, artist_id, play_count, created_at, updated_at) SELECT gen_random_uuid(), 'many' || n, %s, 'artist', %s, 1, %s FROM generate_series(1, 150) n",
            self::id('user', 2),
            self::id('artist', 1),
            self::STAMPS,
        ));
        $members = ['activity user ' . trim(self::id('user', 2), "'") => 1, 'admin-metadata admin *' => 1, 'recommendations user ' . trim(self::id('user', 2), "'") => 1];

        self::assertSame([$members, [], $members, [], $members], $this->recorded([
            "UPDATE media_activities SET play_count = play_count + 1 WHERE public_id LIKE 'many%'",
            "UPDATE media_activities SET recent_play_ids = '[1]', updated_at = clock_timestamp() WHERE public_id LIKE 'many%'",
            "UPDATE media_activities SET play_count = play_count + (public_id = 'many7')::integer, updated_at = clock_timestamp() WHERE public_id LIKE 'many%'",
            'UPDATE media_activities SET play_count = 0 WHERE false',
            "DELETE FROM media_activities WHERE public_id LIKE 'many%'",
        ]));
    }

    /** @return iterable<string, array{int}> */
    public static function listenersOfAnArtist(): iterable
    {
        yield 'nobody' => [0];
        yield 'a few members' => [3];
        yield 'several hundred members' => [400];
    }

    #[DataProvider('listenersOfAnArtist')]
    public function testAnArtistReachesThoseWhoPlayedIt(int $listeners): void
    {
        $this->fill();
        $artist = $this->artists(1)[0];
        $this->connection->executeStatement(sprintf(
            "INSERT INTO users (id, public_id, name, email, created_at, updated_at) SELECT gen_random_uuid(), 'listener' || n, 'Ove Sprogøe', 'listener' || n || '@baander.app', %s FROM generate_series(1, %d) n",
            self::STAMPS,
            $listeners,
        ));
        $this->connection->executeStatement(sprintf(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, artist_id, created_at, updated_at) SELECT gen_random_uuid(), public_id || '-' || n, id, 'artist', '%s', %s FROM users, generate_series(1, 3) n WHERE public_id LIKE 'listener%%'",
            $artist,
            self::STAMPS,
        ));
        $another = trim(self::id('artist', 1), "'");
        $this->connection->executeStatement('DELETE FROM artist_loves');

        // The artist of a song is often the artist of its album too.
        foreach ([[$artist, $artist], [$artist, $another]] as $artists) {
            $named = '{' . implode(',', $artists) . '}';
            $members = $this->connection->fetchFirstColumn('SELECT DISTINCT user_id::text COLLATE "C" FROM media_activities WHERE artist_id = ANY(CAST(? AS uuid[])) ORDER BY 1', [$named]);

            self::assertSame($members, $this->connection->fetchFirstColumn("SELECT scope_id COLLATE \"C\" FROM query_live_dependents('{activity}', false, '{}', '{}', CAST(? AS uuid[]), '{}') ORDER BY 1", [$named]));
            self::assertGreaterThanOrEqual($listeners, count($members));
        }
    }

    /**
     * The functions keep one plan for all artists, which expects that each has plays. With so few artists, PostgreSQL
     * expects to find some of them early in a scan of the whole table, and an import credits artists without any.
     */
    public function testASongOfAnArtistWithoutPlaysDoesNotReadThePlaysOfOthers(): void
    {
        $this->fill();
        [$unheard, $played] = [$this->artists(1)[0], $this->artists(30)];
        // Foreign keys and captures of this many plays would take longer than the test.
        $this->connection->executeStatement('SET LOCAL session_replication_role = replica');
        $this->connection->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, artist_id, created_at, updated_at) SELECT gen_random_uuid(), 'played' || n, " . self::id('user', 2) . ", 'artist', (CAST(? AS uuid[]))[1 + n % 30], " . self::STAMPS . ' FROM generate_series(1, 10000) n',
            ['{' . implode(',', $played) . '}'],
        );
        $this->connection->executeStatement('SET LOCAL session_replication_role = origin');
        $this->connection->executeStatement('ANALYZE media_activities');
        // The plans that this session kept are for the few plays of before.
        $this->connection->executeStatement('DISCARD PLANS');
        // Rows that sequential scans of the table and scans of its indexes returned in this transaction.
        $read = fn (): int => (int) $this->connection->fetchOne("SELECT sum(pg_stat_get_xact_tuples_returned(relation)) FROM (SELECT indexrelid FROM pg_index WHERE indrelid = CAST('media_activities' AS regclass) UNION ALL SELECT CAST('media_activities' AS regclass)) relations (relation)");

        $before = $read();
        $this->connection->executeStatement("INSERT INTO artist_song (id, artist_id, song_id, credited_name) VALUES (gen_random_uuid(), ?, {$this->pick('song')}, 'Ghita Nørby')", [$unheard]);

        self::assertLessThan(1000, $read() - $before);
    }

    /** @return iterable<string, array{string}> */
    public static function tablesOfAnAccount(): iterable
    {
        yield 'plays' => ['media_activities'];
        yield 'loves' => ['song_loves'];
    }

    /**
     * The cascade runs the child's statement triggers again, which drops the call that the statement itself had queued,
     * and its condition then refuses the new one. Two statements record both.
     */
    #[DataProvider('tablesOfAnAccount')]
    public function testAStatementThatAlsoDeletesAParentDoesNotRecordTheChild(string $table): void
    {
        $this->fill();
        foreach ([2, 3] as $member) {
            $this->connection->executeStatement("DELETE FROM {$table} WHERE user_id = " . self::id('user', $member));
            $this->connection->executeStatement($table === 'song_loves'
                ? 'INSERT INTO song_loves (song_id, user_id, loved_at) VALUES (' . self::id('song', 1) . ', ' . self::id('user', $member) . ', now())'
                : "INSERT INTO media_activities (id, public_id, user_id, activity_type, created_at, updated_at) VALUES ({$this->unused()}, " . self::id('user', $member) . ", 'song', " . self::STAMPS . ')');
        }
        $child = "DELETE FROM {$table} WHERE user_id = " . self::id('user', 2);
        $parent = 'DELETE FROM users WHERE id = ' . self::id('user', 3);
        $activity = 'activity user ' . trim(self::id('user', 2), "'");

        // What the first statement changes stays.
        [, $together, $apart] = $this->recorded(['SELECT 1', "WITH dropped AS ({$child}) {$parent}", $child]);

        self::assertArrayNotHasKey($activity, $together);
        self::assertArrayHasKey('activity user ' . trim(self::id('user', 3), "'"), $together);
        self::assertSame(1, $apart[$activity] ?? 0);
    }

    /** Puts a row trigger in the place of each statement trigger, with the same columns, families and routes. */
    private function captureRowByRow(): void
    {
        foreach (self::EVENTS as $table => $events) {
            foreach ($events as $event) {
                $definition = (string) $this->connection->fetchOne(
                    'SELECT pg_get_triggerdef(oid) FROM pg_trigger WHERE tgrelid = CAST(? AS regclass) AND tgname = ?',
                    [$table, 'query_capture_' . $event],
                );
                self::assertStringContainsString('FOR EACH STATEMENT', $definition);
                $this->connection->executeStatement("DROP TRIGGER query_capture_{$event} ON {$table}");
                $this->connection->executeStatement((string) preg_replace(
                    ['/ AFTER (UPDATE|DELETE) ON /', '/ REFERENCING .* FOR EACH STATEMENT /', "/query_live_capture_\\w+\\(('[^']*', '[^']*', '[^']*').*\\)$/"],
                    [' BEFORE $1 ON ', ' FOR EACH ROW ', 'query_live_capture_row($1)'],
                    $definition,
                ));
            }
        }
    }

    /**
     * Runs the statements one after the other and takes all of them back. Every third one stays for those after it.
     *
     * @param list<string> $statements
     *
     * @return list<array<string, int>> how often each statement recorded a scope, without the statements that failed
     */
    private function recorded(array $statements): array
    {
        $recorded = [];
        $this->connection->createSavepoint('before_all');
        foreach ($statements as $place => $statement) {
            $this->connection->executeStatement('DELETE FROM query_change_inbox');
            $this->connection->createSavepoint('before_one');
            try {
                $this->connection->executeStatement($statement);
                $recorded[] = array_map(intval(...), $this->connection->fetchAllKeyValue("SELECT concat_ws(' ', family, scope_kind, scope_id) AS scope, count(*) FROM query_change_inbox GROUP BY scope ORDER BY scope"));
                if ($place % 3 === 0) {
                    $this->connection->releaseSavepoint('before_one');
                    continue;
                }
            } catch (DriverException $refused) {
                // A row that an earlier statement removed, or a credit that exists.
                self::assertStringStartsWith('23', (string) $refused->getSQLState(), $statement . "\n" . $refused->getMessage());
                $recorded[] = [];
            }
            $this->connection->rollbackSavepoint('before_one');
        }
        $this->connection->rollbackSavepoint('before_all');

        return $recorded;
    }

    private static function id(string $kind, int $number): string
    {
        $kinds = array_keys(self::ITEMS);

        return sprintf("'00000000-0000-4%03x-8000-%012x'", array_search($kind, $kinds, true), $number);
    }

    private function pick(string $kind): string
    {
        return self::id($kind, $this->random->getInt(1, self::ITEMS[$kind]));
    }

    private function picks(string $kind): string
    {
        return array_map(fn (): string => $this->pick($kind), range(1, $this->random->getInt(1, 4))) |> (static fn (array $ids): string => implode(', ', $ids));
    }

    /** @param list<string> $choices */
    private function oneOf(array $choices): string
    {
        return $choices[$this->random->getInt(0, count($choices) - 1)];
    }

    private function orNull(string $value): string
    {
        return $this->random->getInt(0, 3) === 0 ? 'NULL' : $value;
    }

    /** An ID and a public ID that no row has. */
    private function unused(): string
    {
        ++$this->last;

        return sprintf("'00000000-0000-4fff-8000-%012x', 'public%d'", $this->last, $this->last);
    }

    /** @return list<string> the IDs of as many new artists, which no row names */
    private function artists(int $count): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn("INSERT INTO artists (id, public_id, name, created_at, updated_at) SELECT gen_random_uuid(), {$this->unusedId()} || n, 'Ghita Nørby', " . self::STAMPS . " FROM generate_series(1, {$count}) n RETURNING id");
    }

    private function unusedId(): string
    {
        return strstr($this->unused(), ',', true) ?: '';
    }

    /**
     * @param \Closure(): string $values the values of one row
     */
    private function insert(string $table, string $columns, \Closure $values, int $most = 4): string
    {
        $rows = array_map(static fn (): string => '(' . $values() . ')', range(1, $this->random->getInt(1, $most)));

        return sprintf('INSERT INTO %s (%s) VALUES %s', $table, $columns, implode(', ', $rows));
    }

    private function songs(): string
    {
        return $this->insert('songs', 'id, public_id, album_id, title, path, size, mime_type, created_at, updated_at', fn (): string => $this->unused() . ", {$this->pick('album')}, 'New', '/new.flac', 1, 'audio/flac', " . self::STAMPS);
    }

    /** @param 'song'|'album' $item */
    private function credits(string $item, int $most = 4): string
    {
        return $this->insert("artist_{$item}", "id, artist_id, {$item}_id, role, credited_name", fn (): string => "{$this->unusedId()}, {$this->pick('artist')}, {$this->pick($item)}, {$this->oneOf(["'primary'", "'featured'", 'NULL'])}, 'Ghita Nørby'", $most);
    }

    private function plays(int $most = 4): string
    {
        return $this->insert(
            'media_activities',
            'id, public_id, user_id, activity_type, song_id, album_id, artist_id, movie_id, play_count, created_at, updated_at',
            fn (): string => "{$this->unused()}, {$this->pick('user')}, 'song', {$this->orNull($this->pick('song'))}, {$this->orNull($this->pick('album'))}, {$this->orNull($this->pick('artist'))}, {$this->oneOf(['NULL', 'NULL', $this->pick('movie')])}, {$this->orNull('1')}, " . self::STAMPS,
            $most,
        );
    }

    private function episodes(): string
    {
        return $this->insert(
            'podcast_episodes',
            'id, public_id, show_id, library_id, relative_path, hash, size, condition, length_ms, tags, title, published_at, published_on, date_source, described, locked_fields, search_key, sort_key, created_at, updated_at',
            fn (): string => "{$this->unused()}, {$this->pick('show')}, {$this->pick('library')}, '', '', 0, 'awaited', 1, '[]', 'Episode', '2026-12-30 12:00:00+00', '2026-12-30', 'feed', '[]', '[]', 'episode', '', " . self::STAMPS,
        );
    }

    private function recommendations(): string
    {
        $item = fn (string $kind): string => "'{$kind}', {$this->pick($kind)}";

        return $this->insert(
            'recommendations',
            'id, public_id, user_id, name, source_type, source_id, target_type, target_id, created_at, updated_at',
            fn (): string => "{$this->unused()}, {$this->orNull($this->pick('user'))}, 'similar', {$item($this->oneOf(['song', 'album', 'artist']))}, {$item($this->oneOf(['song', 'artist']))}, " . self::STAMPS,
        );
    }

    private function fill(): void
    {
        $named = [
            'user' => ['users', 'name, email, roles', static fn (int $n): string => "'Ove Sprogøe', 'member{$n}@baander.app', '[\"" . ($n === 1 ? 'ROLE_ADMIN' : 'ROLE_USER') . "\"]'"],
            'library' => ['libraries', 'name, slug, path, type', static fn (int $n): string => "'Music', 'music{$n}', '/music{$n}', 'music'"],
            'artist' => ['artists', 'name', static fn (): string => "'Ghita Nørby'"],
            'album' => ['albums', 'library_id, title, type', fn (): string => $this->pick('library') . ", 'Album', 'studio'"],
            'song' => ['songs', 'album_id, title, path, size, mime_type', fn (int $n): string => "{$this->pick('album')}, 'Song', '/{$n}.flac', 1, 'audio/flac'"],
            'movie' => ['movies', 'library_id, title', fn (): string => $this->pick('library') . ", 'Movie'"],
            'genre' => ['genres', 'name, slug', static fn (int $n): string => "'Jazz {$n}', 'jazz{$n}'"],
            'show' => ['podcast_shows', 'library_id, title, described, locked_fields, search_key', fn (): string => $this->pick('library') . ", 'Show', '[]', '[]', 'show'"],
            'image' => ['images', 'path, extension, mime_type, size, width, height, imageable_type, album_id, artist_id', fn (): string => "'/cover.jpg', 'jpg', 'image/jpeg', 1, 1, 1, 'album', {$this->pick('album')}, {$this->pick('artist')}"],
        ];
        foreach ($named as $kind => [$table, $columns, $values]) {
            foreach (range(1, self::ITEMS[$kind]) as $number) {
                $this->connection->executeStatement("INSERT INTO {$table} (id, public_id, {$columns}, created_at, updated_at) VALUES (" . self::id($kind, $number) . ", '{$kind}{$number}', {$values($number)}, " . self::STAMPS . ')');
            }
        }
        foreach (range(1, 6) as $ignored) {
            $playlist = $this->unusedId();
            $this->connection->executeStatement($this->episodes());
            foreach ([
                $this->credits('song', 6), $this->credits('album'), $this->plays(6), $this->recommendations(),
                "INSERT INTO user_library_access (user_id, library_id, granted_at) VALUES ({$this->pick('user')}, {$this->pick('library')}, now())",
                "INSERT INTO genre_song (id, genre_id, song_id) VALUES ({$this->unusedId()}, {$this->pick('genre')}, {$this->pick('song')})",
                "INSERT INTO album_match_states (album_id, state, source, due_at) VALUES ({$this->pick('album')}, 'requested', 'ingest', now())",
                "INSERT INTO song_loves (song_id, user_id, loved_at) VALUES ({$this->pick('song')}, {$this->pick('user')}, now())",
                "INSERT INTO album_loves (album_id, user_id, loved_at) VALUES ({$this->pick('album')}, {$this->pick('user')}, now())",
                "INSERT INTO artist_loves (artist_id, user_id, loved_at) VALUES ({$this->pick('artist')}, {$this->pick('user')}, now())",
                "INSERT INTO playlists (id, public_id, user_id, name, created_at, updated_at) VALUES ({$playlist}, {$playlist}, {$this->pick('user')}, 'Evening', " . self::STAMPS . ')',
                "INSERT INTO playlist_collaborators (id, playlist_id, user_id, role, created_at, updated_at) VALUES ({$this->unusedId()}, {$playlist}, {$this->pick('user')}, 'editor', " . self::STAMPS . ')',
                "INSERT INTO playlist_song (id, playlist_id, song_id, position, created_at, updated_at) VALUES ({$this->unusedId()}, {$playlist}, {$this->pick('song')}, 0, " . self::STAMPS . ')',
            ] as $statement) {
                $this->connection->executeStatement($statement . ' ON CONFLICT DO NOTHING');
            }
        }
    }

    private function statement(): string
    {
        $creditOf = fn (string $item, string $to): string => "UPDATE artist_{$item} credit SET artist_id = {$to} WHERE artist_id = {$this->pick('artist')} AND NOT EXISTS (SELECT 1 FROM artist_{$item} kept WHERE kept.artist_id = {$to} AND kept.{$item}_id = credit.{$item}_id)";

        return match ($this->random->getInt(0, 34)) {
            0 => $this->songs(),
            1 => "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES ({$this->pick('song')}, 'kept', {$this->pick('album')}, 'Again', '/again.flac', 1, 'audio/flac', " . self::STAMPS . ') ON CONFLICT (id) DO UPDATE SET album_id = EXCLUDED.album_id',
            2, 3 => "UPDATE songs SET title = title || {$this->oneOf(["''", "'!'"])}, updated_at = clock_timestamp() WHERE id IN ({$this->picks('song')})",
            4, 5 => "UPDATE songs SET album_id = {$this->pick('album')} WHERE {$this->oneOf(["album_id = {$this->pick('album')}", "id IN ({$this->picks('song')})"])}",
            6 => "UPDATE songs SET match_checked_at = now(), lyrics_from_file = true WHERE id IN ({$this->picks('song')})",
            7 => "UPDATE songs SET comment = {$this->oneOf(['NULL', "'Comment'"])}, locked_fields = {$this->oneOf(["'{}'", "'{\"title\": true}'"])} WHERE id IN ({$this->picks('song')})",
            8 => "DELETE FROM songs WHERE id IN ({$this->picks('song')})",
            9, 10 => $this->credits('song') . ' ON CONFLICT DO NOTHING',
            11 => $this->credits('song', 1) . " ON CONFLICT (artist_id, song_id, role) DO UPDATE SET credited_name = {$this->oneOf(["'Ghita Nørby'", "'Ove Sprogøe'"])}",
            12, 13 => $creditOf('song', $this->pick('artist')),
            14 => "UPDATE artist_song SET song_id = {$this->pick('song')}, role = {$this->oneOf(['NULL', "'composer'"])} WHERE id = (SELECT id FROM artist_song ORDER BY id LIMIT 1)",
            15 => "UPDATE artist_song SET credited_name = {$this->oneOf(['credited_name', "'Ove Sprogøe'"])} WHERE song_id IN ({$this->picks('song')})",
            16, 17 => "DELETE FROM artist_song WHERE {$this->oneOf(["artist_id = {$this->pick('artist')}", "song_id IN ({$this->picks('song')})", 'false'])}",
            18 => $this->credits('album') . ' ON CONFLICT DO NOTHING',
            19, 20 => $creditOf('album', $this->pick('artist')),
            21 => "DELETE FROM artist_album WHERE {$this->oneOf(["artist_id = {$this->pick('artist')}", "album_id IN ({$this->picks('album')})"])}",
            22 => $this->plays() . ' ON CONFLICT DO NOTHING',
            23 => $this->plays(1) . ' ON CONFLICT (user_id, song_id) DO UPDATE SET play_count = ' . $this->random->getInt(1, 2),
            24 => "UPDATE media_activities SET {$this->oneOf(['play_count = coalesce(play_count, 0) + 1', "recent_play_ids = '[1]'", 'song_id = NULL'])} WHERE user_id IN ({$this->picks('user')})",
            25 => "UPDATE media_activities SET artist_id = {$this->orNull($this->pick('artist'))} WHERE artist_id = {$this->pick('artist')}",
            26 => "WITH dropped AS (DELETE FROM media_activities WHERE user_id = {$this->pick('user')}) UPDATE media_activities SET play_count = 9 WHERE song_id IN ({$this->picks('song')}) AND user_id <> {$this->pick('user')}",
            27 => "DELETE FROM media_activities WHERE {$this->oneOf(["user_id IN ({$this->picks('user')})", "song_id IN ({$this->picks('song')})"])}",
            28 => "UPDATE recommendations SET target_id = {$this->pick('artist')}, score = score + 1 WHERE target_type = 'artist'",
            29 => $this->episodes(),
            30 => "UPDATE podcast_episodes SET {$this->oneOf(["title = 'Renamed'", 'search_key = title', "library_id = {$this->pick('library')}", "cover_image_id = {$this->pick('image')}"])} WHERE show_id = {$this->pick('show')}",
            31 => "DELETE FROM podcast_episodes WHERE show_id = {$this->pick('show')}",
            32 => "DELETE FROM album_match_states WHERE source = {$this->oneOf(["'ingest'", "'admin'"])}",
            33 => "UPDATE genre_song SET position = {$this->random->getInt(0, 1)}",
            34 => $this->oneOf([
                "DELETE FROM libraries WHERE id = {$this->pick('library')}", "DELETE FROM albums WHERE id IN ({$this->picks('album')})", "DELETE FROM artists WHERE id = {$this->pick('artist')}",
                "DELETE FROM users WHERE id = {$this->pick('user')}", "DELETE FROM images WHERE id = {$this->pick('image')}", "DELETE FROM podcast_shows WHERE id = {$this->pick('show')}",
            ]),
        };
    }
}
