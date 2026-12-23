<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Domain\ValueObject\AlbumMatchReviewReason;
use App\Catalog\Domain\ValueObject\AlbumMatchSource;
use App\Catalog\Domain\ValueObject\AlbumMatchStatus;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An album stores the MusicBrainz release it matched and the time of the match, a song the fields a
 * match set and the time a match last compared it, and a table beside the albums records which of
 * them wait for a match or a review and which request a queue run has claimed. The album and song
 * matches reach the catalog's live-update audience, the match states reach admins only, and a
 * song's comparison time reaches no one.
 */
final class MusicBrainzMatchSchemaTest extends TestCase
{
    private const array TABLES = ['libraries', 'albums', 'songs', 'album_match_states', 'query_change_inbox'];
    private const string RELEASE_ID = '6d1c3e5a-0b2f-4a7e-9c1d-3f5e7a9b1c2d';
    private const string CLAIM_ID = '0199bf3c-8a00-7000-8000-0a07c0de9e05';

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
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'musicbrainz_match_schema_' . (random_bytes(8) |> bin2hex(...));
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

    public function testTheMatchColumnsAndTableCarryTheirTypesAndNamedConstraints(): void
    {
        self::assertSame([
            ['albums', 'matched_at', 'timestamp with time zone', 'YES', null],
            ['albums', 'release_mbid', 'text', 'YES', null],
            ['songs', 'match_checked_at', 'timestamp with time zone', 'YES', null],
            ['songs', 'matched_fields', 'jsonb', 'NO', "'[]'::jsonb"],
        ], $this->columns(['albums', 'songs'], ['release_mbid', 'matched_at', 'matched_fields', 'match_checked_at']));
        self::assertSame([
            ['album_match_states', 'album_id', 'uuid', 'NO', null],
            ['album_match_states', 'best_score', 'smallint', 'YES', null],
            ['album_match_states', 'checked_at', 'timestamp with time zone', 'YES', null],
            ['album_match_states', 'checked_song_count', 'integer', 'YES', null],
            ['album_match_states', 'claim_expires_at', 'timestamp with time zone', 'YES', null],
            ['album_match_states', 'claim_id', 'uuid', 'YES', null],
            ['album_match_states', 'due_at', 'timestamp with time zone', 'NO', null],
            ['album_match_states', 'next_due_at', 'timestamp with time zone', 'YES', null],
            ['album_match_states', 'reason', 'text', 'YES', null],
            ['album_match_states', 'source', 'text', 'NO', null],
            ['album_match_states', 'state', 'text', 'NO', null],
        ], $this->columns(['album_match_states']));
        self::assertSame([
            ['album_match_states', 'album_match_states_pkey', 'p'],
            ['album_match_states', 'chk_album_match_states_claim', 'c'],
            ['album_match_states', 'chk_album_match_states_reason', 'c'],
            ['album_match_states', 'chk_album_match_states_review', 'c'],
            ['album_match_states', 'chk_album_match_states_source', 'c'],
            ['album_match_states', 'chk_album_match_states_state', 'c'],
            ['album_match_states', 'fk_album_match_states_album_id', 'f'],
            ['albums', 'chk_albums_release_mbid_format', 'c'],
        ], $this->constraints());
        self::assertSame(
            'CREATE INDEX idx_album_match_states_state_due_at ON public.album_match_states USING btree (state, due_at)',
            $this->connection->fetchOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'idx_album_match_states_state_due_at'"),
        );
    }

    public function testAnAlbumTakesALowercaseReleaseId(): void
    {
        $this->connection->executeStatement('UPDATE albums SET release_mbid = ? WHERE id = ?', [self::RELEASE_ID, $this->albumId->toString()]);

        self::assertSame(self::RELEASE_ID, $this->connection->fetchOne('SELECT release_mbid FROM albums WHERE id = ?', [$this->albumId->toString()]));
    }

    #[DataProvider('malformedReleaseIds')]
    public function testAMalformedReleaseIdIsRefused(string $releaseId): void
    {
        $this->assertViolates('23514', 'chk_albums_release_mbid_format', fn () => $this->connection->executeStatement(
            'UPDATE albums SET release_mbid = ? WHERE id = ?',
            [$releaseId, $this->albumId->toString()],
        ));
        self::assertNull($this->connection->fetchOne('SELECT release_mbid FROM albums WHERE id = ?', [$this->albumId->toString()]));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedReleaseIds(): iterable
    {
        yield 'uppercase' => [strtoupper(self::RELEASE_ID)];
        yield 'without hyphens' => [str_replace('-', '', self::RELEASE_ID)];
        yield 'with braces' => ['{' . self::RELEASE_ID . '}'];
        yield 'with a trailing space' => [self::RELEASE_ID . ' '];
        yield 'empty' => [''];
        yield 'not an ID' => ['F-1 Trillion: Long Bed'];
    }

    public function testEveryStatusSourceAndReasonTheCatalogKnowsIsStored(): void
    {
        $combinations = [
            // A review always names its reason.
            ...array_map(static fn (AlbumMatchStatus $status): array => [$status->value, AlbumMatchSource::Admin->value, $status === AlbumMatchStatus::NeedsReview ? AlbumMatchReviewReason::LowScore->value : null], AlbumMatchStatus::cases()),
            ...array_map(static fn (AlbumMatchSource $source): array => [AlbumMatchStatus::Requested->value, $source->value, null], AlbumMatchSource::cases()),
            ...array_map(static fn (AlbumMatchReviewReason $reason): array => [AlbumMatchStatus::NeedsReview->value, AlbumMatchSource::Ingest->value, $reason->value], AlbumMatchReviewReason::cases()),
        ];

        $stored = [];
        foreach ($combinations as $combination) {
            $this->matchState(...$combination);
            $stored[] = $this->connection->fetchNumeric('SELECT state, source, reason FROM album_match_states');
            $this->connection->executeStatement('DELETE FROM album_match_states');
        }

        self::assertSame($combinations, $stored);
    }

    /** @param array{0: string, 1: string, 2: ?string, 3?: bool} $row state, source, reason and whether the matcher checked it */
    #[DataProvider('unknownMatchStates')]
    public function testAMatchStateOutsideTheKnownValuesIsRefused(array $row, string $violated): void
    {
        $this->assertViolates('23514', $violated, fn () => $this->matchState(...$row));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM album_match_states'));
    }

    /** @return iterable<string, array{array{0: string, 1: string, 2: ?string, 3?: bool}, string}> */
    public static function unknownMatchStates(): iterable
    {
        yield 'state' => [['matched', 'admin', null], 'chk_album_match_states_state'];
        yield 'source' => [['requested', 'scan', null], 'chk_album_match_states_source'];
        yield 'reason' => [['needs_review', 'ingest', 'unknown'], 'chk_album_match_states_reason'];
        yield 'review without a reason' => [['needs_review', 'ingest', null], 'chk_album_match_states_review'];
        yield 'review without a check time' => [['needs_review', 'ingest', 'low_score', false], 'chk_album_match_states_review'];
    }

    public function testAMatchStateNeedsAnAlbum(): void
    {
        $this->albumId = Uuid::generate();

        $this->assertViolates('23503', 'fk_album_match_states_album_id', fn () => $this->matchState('requested', 'admin', null));
    }

    public function testDeletingAnAlbumRemovesItsMatchState(): void
    {
        $this->matchState('needs_review', 'ingest', 'track_count_differs');

        $this->connection->executeStatement('DELETE FROM albums WHERE id = ?', [$this->albumId->toString()]);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM album_match_states'));
    }

    public function testARequestHoldsAClaimWithOrWithoutARequestMadeMeanwhile(): void
    {
        $this->matchState('requested', 'ingest', null);

        $this->connection->executeStatement(
            "UPDATE album_match_states SET claim_id = ?, claim_expires_at = clock_timestamp() + interval '15 minutes'",
            [self::CLAIM_ID],
        );
        $this->connection->executeStatement("UPDATE album_match_states SET next_due_at = clock_timestamp() + interval '5 minutes'");

        self::assertSame(
            ['claim_id' => self::CLAIM_ID, 'claimed' => true, 'waiting' => true],
            $this->connection->fetchAssociative('SELECT claim_id, claim_expires_at IS NOT NULL AS claimed, next_due_at IS NOT NULL AS waiting FROM album_match_states'),
        );
    }

    #[DataProvider('claimsOutsideTheRules')]
    public function testAClaimOutsideItsRulesIsRefused(string $state, string $assignment): void
    {
        $this->matchState($state, 'ingest', $state === 'needs_review' ? 'low_score' : null);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM album_match_states');

        $this->assertViolates('23514', 'chk_album_match_states_claim', fn () => $this->connection->executeStatement('UPDATE album_match_states SET ' . $assignment));
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM album_match_states'));
    }

    /** @return iterable<string, array{string, string}> the row's state and the change made to it */
    public static function claimsOutsideTheRules(): iterable
    {
        $claim = "claim_id = '" . self::CLAIM_ID . "'";
        $expiry = "claim_expires_at = clock_timestamp() + interval '15 minutes'";

        yield 'a claim on a review' => ['needs_review', $claim . ', ' . $expiry];
        yield 'a claim without an expiry' => ['requested', $claim];
        yield 'an expiry without a claim' => ['requested', $expiry];
        yield 'a request made meanwhile without a claim' => ['requested', 'next_due_at = clock_timestamp()'];
    }

    #[DataProvider('matchColumns')]
    public function testChangingAMatchColumnPublishesTheCatalogsLiveUpdate(string $table, string $assignment): void
    {
        $row = $table === 'songs' ? $this->songId : $this->albumId;
        $before = $this->lastLiveChange();

        $this->connection->executeStatement("UPDATE {$table} SET {$assignment} WHERE id = ?", [$row->toString()]);

        self::assertSame([
            ['admin-metadata', 'admin', '*'],
            ['catalog', 'library', $this->libraryId->toString()],
            ['libraries', 'library', $this->libraryId->toString()],
        ], $this->liveChangesAfter($before));
    }

    /** @return iterable<string, array{string, string}> table and the change made to the seeded row */
    public static function matchColumns(): iterable
    {
        yield 'album release ID' => ['albums', "release_mbid = '" . self::RELEASE_ID . "'"];
        yield 'album match time' => ['albums', "matched_at = '2026-11-14 12:30:00+00'"];
        yield 'song matched fields' => ['songs', "matched_fields = '[\"title\", \"credits\"]'"];
    }

    public function testMarkingASongAsComparedAlonePublishesNoLiveUpdate(): void
    {
        $before = $this->lastLiveChange();

        $marked = $this->connection->executeStatement('UPDATE songs SET match_checked_at = clock_timestamp() WHERE id = ?', [$this->songId->toString()]);

        self::assertSame(1, $marked);
        self::assertSame([], $this->liveChangesAfter($before));
    }

    public function testMatchStateChangesReachOnlyAdmins(): void
    {
        $adminOnly = [['admin-metadata', 'admin', '*']];

        $before = $this->lastLiveChange();
        $this->matchState('requested', 'ingest', null);
        self::assertSame($adminOnly, $this->liveChangesAfter($before), 'Requesting a match');

        $before = $this->lastLiveChange();
        $this->connection->executeStatement("UPDATE album_match_states SET state = 'needs_review', reason = 'close_runner_up', checked_song_count = 27, checked_at = clock_timestamp(), best_score = 88");
        self::assertSame($adminOnly, $this->liveChangesAfter($before), 'Marking the album for review');

        $before = $this->lastLiveChange();
        $this->connection->executeStatement('DELETE FROM album_match_states');
        self::assertSame($adminOnly, $this->liveChangesAfter($before), 'Clearing the mark');
    }

    private function seedCatalog(): void
    {
        $this->libraryId = Uuid::generate();
        $this->albumId = Uuid::generate();
        $this->songId = Uuid::generate();
        $this->connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at) VALUES (?, ?, 'Country', 'country', '/country', 'music', clock_timestamp(), clock_timestamp())",
            [$this->libraryId->toString(), new PublicId()->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'F-1 Trillion: Long Bed', 'album', clock_timestamp(), clock_timestamp())",
            [$this->albumId->toString(), new PublicId()->toString(), $this->libraryId->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, 'Pour Me A Drink', '/country/pour-me-a-drink.flac', 1, 'audio/flac', clock_timestamp(), clock_timestamp())",
            [$this->songId->toString(), new PublicId()->toString(), $this->albumId->toString()],
        );
    }

    /** @param ?bool $checked whether the row carries a check time; by default only a review does */
    private function matchState(string $state, string $source, ?string $reason, ?bool $checked = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO album_match_states (album_id, state, source, due_at, reason, checked_at)'
            . ' VALUES (?, ?, ?, clock_timestamp(), ?, CASE WHEN ? THEN clock_timestamp() END)',
            [$this->albumId->toString(), $state, $source, $reason, $checked ?? $state === 'needs_review'],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN],
        );
    }

    /**
     * @param list<string>      $tables
     * @param list<string>|null $columns every column of the tables when null
     *
     * @return list<array{string, string, string, string, ?string}> table, column, type, nullability and default in the migrated schema
     */
    private function columns(array $tables, ?array $columns = null): array
    {
        return $this->connection->fetchAllNumeric(
            'SELECT table_name, column_name, data_type, is_nullable, column_default FROM information_schema.columns'
            . " WHERE table_schema = 'public' AND table_name = ANY(?::text[])"
            . ($columns === null ? '' : ' AND column_name = ANY(?::text[])')
            . ' ORDER BY table_name COLLATE "C", column_name COLLATE "C"',
            [$this->textArray($tables), ...($columns === null ? [] : [$this->textArray($columns)])],
        );
    }

    /** @return list<array{string, string, string}> table, name and kind of each key and check a match relies on in the migrated schema */
    private function constraints(): array
    {
        return $this->connection->fetchAllNumeric(<<<'SQL'
            SELECT t.relname::text, c.conname::text, c.contype::text FROM pg_constraint c
            JOIN pg_class t ON t.oid = c.conrelid JOIN pg_namespace n ON n.oid = c.connamespace
            WHERE n.nspname = 'public' AND c.contype IN ('p', 'c', 'f')
              AND (t.relname = 'album_match_states' OR c.conname = 'chk_albums_release_mbid_format')
            ORDER BY t.relname::text COLLATE "C", c.conname::text COLLATE "C"
            SQL);
    }

    /** @param list<string> $values */
    private function textArray(array $values): string
    {
        return '{' . implode(',', $values) . '}';
    }

    private function lastLiveChange(): int
    {
        return (int) $this->connection->fetchOne('SELECT coalesce(max(id), 0) FROM query_change_inbox');
    }

    /** @return list<array{string, string, string}> family, scope kind and scope of each change recorded after $id */
    private function liveChangesAfter(int $id): array
    {
        return $this->connection->fetchAllNumeric(
            'SELECT family::text, scope_kind::text, scope_id::text FROM query_change_inbox WHERE id > ?'
            . ' GROUP BY 1, 2, 3 ORDER BY family::text COLLATE "C", scope_kind::text COLLATE "C", scope_id::text COLLATE "C"',
            [$id],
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
