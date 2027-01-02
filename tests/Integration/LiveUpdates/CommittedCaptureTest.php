<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveUpdates;

use App\Auth\Domain\Event\UserRegistered;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Infrastructure\Event\OutboxEventDispatcher;
use App\Tests\Support\FixtureSchema;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Uuid;

final class CommittedCaptureTest extends TestCase
{
    private const array STAMPS = ['created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00'];

    private Connection $writer;
    private Connection $observer;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $this->writer = RecordedConnection::open($params);
        $this->observer = DriverManager::getConnection($params);
        $this->schema = FixtureSchema::take('live_capture');
        foreach ([$this->writer, $this->observer] as $connection) {
            $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->writer)) {
            return;
        }
        foreach ([$this->writer, $this->observer] as $connection) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
        $this->writer->close();
        $this->observer->close();
    }

    public function testInstalledCaptureMatchesEveryDeclaredSourceAndRelevantColumn(): void
    {
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . '/Fixtures/LiveUpdates/capture-sources.json'), true, flags: JSON_THROW_ON_ERROR);
        $actual = $this->observer->fetchFirstColumn(<<<'SQL'
            SELECT DISTINCT c.relname FROM pg_trigger t
            JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = :schema AND NOT t.tgisinternal
              AND pg_get_triggerdef(t.oid) LIKE '%query_%'
            ORDER BY c.relname
            SQL, ['schema' => $this->schema]);
        $expected = array_column(array_filter($manifest['sources'], static fn(array $source): bool => $source['classification'] === 'capture'), 'table');
        sort($expected);
        self::assertSame($expected, $actual);
        $definitions = $this->observer->fetchAllAssociative(<<<'SQL'
            SELECT c.relname, pg_get_triggerdef(t.oid) definition FROM pg_trigger t
            JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = :schema AND NOT t.tgisinternal
            SQL, ['schema' => $this->schema]);
        foreach ($manifest['sources'] as $source) {
            if ($source['classification'] !== 'capture') {
                continue;
            }
            $tableTriggers = array_filter($definitions, static fn(array $row): bool => $row['relname'] === $source['table']);
            $installed = implode(' ', array_column($tableTriggers, 'definition'));
            self::assertStringContainsString('{' . implode(',', $source['relevant_columns']) . '}', $installed, $source['table'] . ' relevant fields drifted from capture review.');
            self::assertStringContainsString('{' . implode(',', $source['families']) . '}', $installed, $source['table'] . ' families drifted from capture review.');
            if (isset($source['families_on_delete'])) {
                $deleted = array_find(array_column($tableTriggers, 'definition'), static fn(string $definition): bool => str_contains($definition, 'BEFORE DELETE'));
                self::assertStringContainsString('{' . implode(',', [...$source['families'], ...$source['families_on_delete']]) . '}', $deleted, $source['table'] . ' families of a deletion drifted from capture review.');
            }
            self::assertStringContainsString('{' . implode(',', $source['scope_routes']) . '}', $installed, $source['table'] . ' scope routes drifted from capture review.');
            foreach ($source['operations'] as $operation) {
                self::assertStringContainsString($operation, $installed, $source['table'] . ' operation lacks capture.');
            }
        }
        self::assertSame('YES', $this->observer->fetchOne("SELECT is_identity FROM information_schema.columns WHERE table_schema = :schema AND table_name = 'query_change_inbox' AND column_name = 'id'", ['schema' => $this->schema]));
        self::assertSame('timestamp with time zone', $this->observer->fetchOne("SELECT data_type FROM information_schema.columns WHERE table_schema = :schema AND table_name = 'query_change_inbox' AND column_name = 'created_at'", ['schema' => $this->schema]));
    }

    public function testScheduledJobInsertIsCaptured(): void
    {
        // A migration that adds a job to an installation is captured like any other insert.
        $this->clearInbox();
        $this->writer->executeStatement(<<<'SQL'
            INSERT INTO scheduled_jobs (
                id, public_id, revision, name, expression, job_type, command, status,
                description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
            )
            SELECT gen_random_uuid(), :public_id, gen_random_uuid(), 'Added after installation',
                expression, job_type, command, status, description, parameters,
                created_at, updated_at, next_run_at, recovery_after, run_count
            FROM scheduled_jobs WHERE id = '01a2221e-ed3d-7870-a5e4-1944229e8870'
            SQL, ['public_id' => (new PublicId())->toString()]);
        self::assertSame([['family' => 'admin-jobs', 'scope_kind' => 'admin', 'scope_id' => '*']], $this->scopes());
    }

    public function testCaptureIsInvisibleBeforeCommitAndDisappearsOnRollback(): void
    {
        $user = $this->user();
        $this->clearInbox();
        $this->writer->beginTransaction();
        $this->notification($user);
        self::assertSame(0, $this->pendingCount());
        self::assertGreaterThan(0, (int) $this->writer->fetchOne('SELECT count(*) FROM query_change_inbox'));
        $this->writer->rollBack();
        self::assertSame(0, $this->pendingCount());
        $this->writer->beginTransaction();
        $this->notification($user);
        $this->writer->commit();
        self::assertSame([['family' => 'notifications', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());
    }

    /** Doctrine changes one row per statement, so an import would tell the readers of an album again with each song. */
    public function testATransactionRecordsAScopeOnceHoweverManyStatementsItHas(): void
    {
        $member = $this->user();
        $album = $this->album($this->library());
        $this->activity($member, 'album', $album);
        $this->clearInbox();

        $this->writer->beginTransaction();
        $this->song($album);
        $of = $this->writer->fetchAllAssociative('SELECT family, scope_kind, scope_id FROM query_change_inbox ORDER BY family, scope_kind, scope_id');
        for ($song = 0; $song < 4; ++$song) {
            $this->song($album);
            $this->writer->executeStatement('UPDATE songs SET title = title || ? WHERE album_id = ?', ['!', $album]);
        }
        $this->writer->commit();

        self::assertContains(['family' => 'activity', 'scope_kind' => 'user', 'scope_id' => $member], $of);
        self::assertSame($of, $this->observer->fetchAllAssociative('SELECT family, scope_kind, scope_id FROM query_change_inbox ORDER BY family, scope_kind, scope_id'));

        $this->song($album);
        self::assertSame(2 * count($of), $this->pendingCount(), 'The next transaction records them for itself.');
    }

    /** The projector can empty the inbox between two transactions, so neither may count on the row of the other. */
    public function testTransactionsThatOverlapRecordTheSameScopeWithoutWaiting(): void
    {
        $album = $this->album($library = $this->library());
        [$first, $second] = [$this->song($album), $this->song($album)];
        $this->clearInbox();
        $this->observer->executeStatement("SET lock_timeout = '100ms'");
        $of = static fn (string $library): string => "SELECT count(*) FROM query_change_inbox WHERE family = 'catalog' AND scope_id = '{$library}'";

        $this->writer->beginTransaction();
        $this->writer->executeStatement("UPDATE songs SET title = 'Solitudevej' WHERE id = ?", [$first]);
        $this->observer->executeStatement("UPDATE songs SET title = 'Le, lykke, le' WHERE id = ?", [$second]);
        self::assertSame(1, (int) $this->observer->fetchOne($of($library)));
        $this->observer->executeStatement('DELETE FROM query_change_inbox');
        $this->writer->commit();

        self::assertSame(1, (int) $this->observer->fetchOne($of($library)));
    }

    public function testAScopeOfAWithdrawnSavepointIsRecordedAgain(): void
    {
        $user = $this->user();
        $this->clearInbox();
        $this->writer->beginTransaction();
        $this->writer->createSavepoint('withdrawn');
        $this->notification($user);
        self::assertSame(1, (int) $this->writer->fetchOne('SELECT count(*) FROM query_change_inbox'));
        $this->writer->rollbackSavepoint('withdrawn');
        self::assertSame(0, (int) $this->writer->fetchOne('SELECT count(*) FROM query_change_inbox'));
        $this->notification($user);
        $this->writer->commit();

        self::assertSame([['family' => 'notifications', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());
    }

    public function testBulkReadChangesCaptureOnlyRecipientsAndNoopsDoNotAppend(): void
    {
        $first = $this->user();
        $second = $this->user();
        for ($i = 0; $i < 30; ++$i) {
            $this->notification($i % 2 === 0 ? $first : $second);
        }
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE notifications SET is_read = true');
        $scopes = $this->scopes();
        self::assertCount(2, $scopes);
        self::assertSame(2, $this->pendingCount(), 'Bulk updates coalesce repeated recipients at statement capture.');
        self::assertEqualsCanonicalizing([$first, $second], array_column($scopes, 'scope_id'));
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE notifications SET is_read = true');
        self::assertSame(0, $this->pendingCount());
        $third = $this->user();
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE notifications SET user_id = ? WHERE user_id = ?', [$third, $first]);
        self::assertEqualsCanonicalizing([$first, $third], array_column($this->scopes(), 'scope_id'));
        self::assertSame(2, $this->pendingCount());
    }

    public function testSecretTimestampAndHeartbeatUpdatesDoNotCapture(): void
    {
        $user = $this->user();
        $this->writer->executeStatement("UPDATE users SET totp_secret_ciphertext = 'initial-secret'::bytea WHERE id = ?", [$user]);
        $this->clearInbox();
        $this->writer->executeStatement("UPDATE users SET password = 'new-secret', totp_secret_ciphertext = 'another-secret'::bytea, totp_last_used_step = 58000000, updated_at = clock_timestamp() WHERE id = ?", [$user]);
        self::assertSame(0, $this->pendingCount());
        $this->library();
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE libraries SET updated_at = clock_timestamp()');
        self::assertSame(0, $this->pendingCount());
        $this->writer->executeStatement("UPDATE users SET name = 'Changed' WHERE id = ?", [$user]);
        self::assertGreaterThan(0, $this->pendingCount());
        self::assertStringNotContainsString('secret', json_encode($this->observer->fetchAllAssociative('SELECT * FROM query_change_inbox'), JSON_THROW_ON_ERROR));
    }

    public function testTotpEnableAndDisableCaptureOnlyVisibleAccountStatus(): void
    {
        $user = $this->user();
        $this->clearInbox();
        $this->writer->executeStatement("UPDATE users SET totp_secret_ciphertext = 'private-secret'::bytea WHERE id = ?", [$user]);
        self::assertSame([['family' => 'account', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());
        $this->clearInbox();
        $this->writer->executeStatement("UPDATE users SET totp_secret_ciphertext = 'rotated-private-secret'::bytea WHERE id = ?", [$user]);
        self::assertSame(0, $this->pendingCount());
        $this->writer->executeStatement('UPDATE users SET totp_secret_ciphertext = NULL WHERE id = ?', [$user]);
        self::assertSame([['family' => 'account', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());
        self::assertStringNotContainsString('secret', json_encode($this->observer->fetchAllAssociative('SELECT * FROM query_change_inbox'), JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string}> */
    public static function tokenPlanModes(): iterable
    {
        yield 'automatic plans after warmup' => ['auto'];
        yield 'generic plans' => ['force_generic_plan'];
        yield 'custom plans' => ['force_custom_plan'];
    }

    #[DataProvider('tokenPlanModes')]
    public function testOAuthCaptureUsesOnlyTheCurrentRoutesUuidReferences(string $planMode): void
    {
        $user = $this->user();
        $client = $this->id();
        $this->writer->insert('oauth_clients', [
            'id' => $client, 'public_id' => bin2hex(random_bytes(8)), 'name' => 'Capture fixture',
            'redirect' => 'https://baander.app/auth/callback',
            'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00',
        ]);
        $this->writer->executeStatement("SELECT set_config('plan_cache_mode', ?, false)", [$planMode]);
        for ($iteration = 0; $iteration < 12; ++$iteration) {
            $access = $this->id();
            $metadata = $this->id();
            $refresh = $this->id();
            $this->clearInbox();
            $this->writer->insert('oauth_access_tokens', [
                'id' => $access, 'token_id' => 'opaque-access-' . bin2hex(random_bytes(24)),
                'user_id' => $user, 'client_id' => $client, 'grant_type' => 'authorization_code', 'credential_epoch' => 0,
                'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00',
            ]);
            $this->assertTokenScopes($user);
            $this->clearInbox();
            $this->writer->executeStatement("UPDATE oauth_access_tokens SET name = 'Renamed' WHERE id = ?", [$access]);
            $this->assertTokenScopes($user);
            $this->clearInbox();
            $this->writer->insert('oauth_token_metadata', [
                'id' => $metadata, 'token_id' => $access, 'device_name' => 'Original device',
                'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00',
            ]);
            $this->assertTokenScopes($user, false);
            $this->clearInbox();
            $this->writer->executeStatement("UPDATE oauth_token_metadata SET device_name = 'Renamed device' WHERE id = ?", [$metadata]);
            $this->assertTokenScopes($user, false);
            $this->clearInbox();
            $this->writer->insert('oauth_refresh_tokens', [
                'id' => $refresh, 'token_id' => 'opaque-refresh-' . bin2hex(random_bytes(24)), 'access_token_id' => $access,
                'credential_epoch' => 0, 'chain_expires_at' => '2027-01-30 12:00:00+00',
                'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00',
            ]);
            $this->assertTokenScopes($user);
            $this->clearInbox();
            $this->writer->executeStatement('UPDATE oauth_refresh_tokens SET revoked = true WHERE id = ?', [$refresh]);
            $this->assertTokenScopes($user);
            foreach (['oauth_token_metadata' => $metadata, 'oauth_refresh_tokens' => $refresh] as $table => $id) {
                if ($iteration === 11) {
                    continue;
                }
                $this->clearInbox();
                $this->writer->delete($table, ['id' => $id]);
                $this->assertTokenScopes($user, $table === 'oauth_refresh_tokens');
            }
            $this->clearInbox();
            if ($iteration === 11) {
                $this->writer->delete('users', ['id' => $user]);
                foreach (['oauth_access_tokens' => $access, 'oauth_token_metadata' => $metadata, 'oauth_refresh_tokens' => $refresh] as $table => $id) {
                    self::assertSame(0, (int) $this->observer->fetchOne("SELECT count(*) FROM $table WHERE id = ?", [$id]));
                }
                self::assertContains(['family' => 'devices', 'scope_kind' => 'user', 'scope_id' => $user], $this->scopes());
            } else {
                $this->writer->delete('oauth_access_tokens', ['id' => $access]);
                $this->assertTokenScopes($user);
            }
        }
        $this->clearInbox();
        $this->writer->insert('oauth_access_tokens', [
            'id' => $access = $this->id(), 'token_id' => 'opaque-client-credentials-' . bin2hex(random_bytes(24)), 'client_id' => $client,
            'grant_type' => 'authorization_code', 'credential_epoch' => 0,
            'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00',
        ]);
        $adminScope = [['family' => 'admin-security', 'scope_kind' => 'admin', 'scope_id' => '*']];
        self::assertSame($adminScope, $this->scopes());
        $this->clearInbox();
        $this->writer->delete('oauth_access_tokens', ['id' => $access]);
        self::assertSame($adminScope, $this->scopes());
    }

    private function assertTokenScopes(string $user, bool $account = true): void
    {
        $expected = [
            ['family' => 'admin-security', 'scope_kind' => 'admin', 'scope_id' => '*'],
            ['family' => 'devices', 'scope_kind' => 'user', 'scope_id' => $user],
        ];
        if ($account) {
            array_unshift($expected, ['family' => 'account', 'scope_kind' => 'user', 'scope_id' => $user]);
        }
        self::assertSame($expected, $this->scopes());
    }

    public function testOwnershipMoveAndCollaboratorRemovalCaptureOldAndNewRecipients(): void
    {
        $first = $this->user();
        $second = $this->user();
        $collaborator = $this->user();
        $playlist = $this->playlist($first);
        $this->writer->insert('playlist_collaborators', ['id' => $this->id(), 'playlist_id' => $playlist, 'user_id' => $collaborator, 'role' => 'editor', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE playlists SET user_id = ? WHERE id = ?', [$second, $playlist]);
        $personal = array_filter($this->scopes(), static fn(array $scope): bool => $scope['family'] === 'playlists' && $scope['scope_kind'] === 'user');
        self::assertEqualsCanonicalizing([$first, $second, $collaborator], array_column($personal, 'scope_id'));
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM playlist_collaborators WHERE playlist_id = ?', [$playlist]);
        self::assertContains(['family' => 'playlists', 'scope_kind' => 'user', 'scope_id' => $collaborator], $this->scopes());
        self::assertNotContains(['family' => 'playlists', 'scope_kind' => 'global', 'scope_id' => '*'], $this->scopes());
    }

    public function testPlaylistEntryStatementsCaptureEachAudienceOnce(): void
    {
        $first = $this->user();
        $second = $this->user();
        $playlists = [$this->playlist($first), $this->playlist($second)];
        $album = $this->album($this->library());
        $songs = [$this->song($album), $this->song($album), $this->song($album)];
        $audiences = static fn (string $playlist, string $owner): array => [
            ['family' => 'playlists', 'scope_kind' => 'playlist', 'scope_id' => $playlist],
            ['family' => 'playlists', 'scope_kind' => 'user', 'scope_id' => $owner],
        ];
        $both = [...$audiences($playlists[0], $first), ...$audiences($playlists[1], $second)];
        $songList = '{' . implode(',', $songs) . '}';

        $this->clearInbox();
        $this->writer->executeStatement(<<<'SQL'
            INSERT INTO playlist_song (id, playlist_id, song_id, position, created_at, updated_at)
            SELECT gen_random_uuid(), playlist, song, place - 1, now(), now()
            FROM unnest(CAST(? AS uuid[])) playlist, unnest(CAST(? AS uuid[])) WITH ORDINALITY entry (song, place)
            SQL, ['{' . implode(',', $playlists) . '}', $songList]);
        self::assertEqualsCanonicalizing($both, $this->scopes());
        self::assertSame(4, $this->pendingCount());

        $this->clearInbox();
        $this->writer->executeStatement('UPDATE playlist_song SET updated_at = clock_timestamp()');
        self::assertSame(0, $this->pendingCount());
        $this->writer->executeStatement('UPDATE playlist_song SET position = position + CASE WHEN playlist_id = ? THEN 1 ELSE 0 END', [$playlists[0]]);
        self::assertEqualsCanonicalizing($audiences($playlists[0], $first), $this->scopes());
        self::assertSame(2, $this->pendingCount());

        $this->writer->executeStatement('DELETE FROM playlist_song WHERE playlist_id = ? AND song_id = ?', [$playlists[1], $songs[0]]);
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE playlist_song SET playlist_id = ? WHERE playlist_id = ? AND song_id = ?', [$playlists[1], $playlists[0], $songs[0]]);
        self::assertEqualsCanonicalizing($both, $this->scopes());

        // Moves the one entry left in the first playlist and adds one to the second.
        $this->writer->executeStatement('DELETE FROM playlist_song WHERE song_id = ? OR (song_id = ? AND playlist_id = ?)', [$songs[2], $songs[1], $playlists[1]]);
        $this->clearInbox();
        $this->writer->executeStatement(<<<'SQL'
            INSERT INTO playlist_song (id, playlist_id, song_id, position, created_at, updated_at)
            SELECT gen_random_uuid(), playlist, ?, 9, now(), now() FROM unnest(CAST(? AS uuid[])) playlist
            ON CONFLICT (playlist_id, song_id) DO UPDATE SET position = EXCLUDED.position
            SQL, [$songs[1], '{' . implode(',', $playlists) . '}']);
        self::assertEqualsCanonicalizing($both, $this->scopes());
        self::assertSame(4, $this->pendingCount());

        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM playlist_song WHERE playlist_id = ?', [$playlists[1]]);
        self::assertEqualsCanonicalizing($audiences($playlists[1], $second), $this->scopes());
        self::assertSame(2, $this->pendingCount());

        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM songs WHERE id = ?', [$songs[1]]);
        foreach ($audiences($playlists[0], $first) as $audience) {
            self::assertContains($audience, $this->scopes());
        }
    }

    public function testPublicPlaylistFlagDoesNotPublishOutsideAuthorizedOwners(): void
    {
        $user = $this->user();
        $playlist = $this->playlist($user);
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE playlists SET is_public = true WHERE id = ?', [$playlist]);
        self::assertContains(['family' => 'playlists', 'scope_kind' => 'user', 'scope_id' => $user], $this->scopes());
        foreach ($this->scopes() as $scope) {
            self::assertNotSame('global', $scope['scope_kind']);
        }
    }

    public function testParentDeleteRetainsPrivateDependentRecipientsBeforeCascades(): void
    {
        $user = $this->user();
        $unrelated = $this->user();
        $library = $this->library();
        $album = $this->album($library);
        $song = $this->song($album);
        $playlist = $this->playlist($user);
        $this->writer->insert('playlist_song', ['id' => $this->id(), 'playlist_id' => $playlist, 'song_id' => $song, 'position' => 0, 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        $this->writer->insert('media_activities', ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'user_id' => $user, 'activity_type' => 'song', 'song_id' => $song, 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM libraries WHERE id = ?', [$library]);
        $scopes = $this->scopes();
        self::assertContains(['family' => 'activity', 'scope_kind' => 'user', 'scope_id' => $user], $scopes);
        self::assertContains(['family' => 'playlists', 'scope_kind' => 'user', 'scope_id' => $user], $scopes);
        self::assertContains(['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library], $scopes);
        foreach ($scopes as $scope) {
            self::assertNotSame($unrelated, $scope['scope_id']);
            if (in_array($scope['family'], ['activity', 'playlists', 'recommendations', 'notifications'], true)) {
                self::assertNotSame('library', $scope['scope_kind'], 'Private dependency families require their own owners.');
            }
        }
    }

    /** The library's own capture stands for every row its cascades delete, so it has to reach whoever such a row reached. */
    public function testDeletingALibraryRecordsTheAudiencesOfItsCascadesOnce(): void
    {
        [$listener, $albumListener, $lover, $owner, $collaborator, $recommended] = array_map(fn (): string => $this->user(), range(1, 6));
        $this->user();
        $library = $this->library();
        $album = $this->album($library);
        $emptyAlbum = $this->album($library);
        $songs = [$this->song($album), $this->song($album)];
        $genre = $this->genre();
        [, , $artist] = $this->lovable('artist');
        $playlist = $this->playlist($owner);
        $this->writer->insert('playlist_collaborators', ['id' => $this->id(), 'playlist_id' => $playlist, 'user_id' => $collaborator] + self::STAMPS);
        foreach ($songs as $place => $song) {
            $this->writer->insert('artist_song', ['id' => $this->id(), 'artist_id' => $artist, 'song_id' => $song, 'credited_name' => 'Fixture']);
            $this->writer->insert('genre_song', ['id' => $this->id(), 'genre_id' => $genre, 'song_id' => $song]);
            $this->writer->insert('lyrics', ['id' => $this->id(), 'song_id' => $song, 'source' => 'fixture'] + self::STAMPS);
            $this->writer->insert('library_file_index', ['id' => $this->id(), 'library_id' => $library, 'path' => '/fixture/' . $song, 'hash' => 'fixture', 'size' => 100, 'extension' => 'flac', 'modified_at' => 1, 'discovered_at' => '2026-10-30 12:00:00+00']);
            $this->writer->insert('playlist_song', ['id' => $this->id(), 'playlist_id' => $playlist, 'song_id' => $song, 'position' => $place] + self::STAMPS);
            $this->activity($listener, 'song', $song);
        }
        foreach ([$album, $emptyAlbum] as $item) {
            $this->writer->insert('artist_album', ['id' => $this->id(), 'artist_id' => $artist, 'album_id' => $item, 'credited_name' => 'Fixture']);
            $this->writer->insert('genre_album', ['id' => $this->id(), 'genre_id' => $genre, 'album_id' => $item]);
            $this->writer->insert('album_match_states', ['album_id' => $item, 'state' => 'requested', 'source' => 'ingest', 'due_at' => '2026-10-30 12:00:00+00']);
            $this->image($item);
        }
        $this->activity($albumListener, 'album', $emptyAlbum);
        $this->writer->insert('song_loves', ['song_id' => $songs[0], 'user_id' => $lover, 'loved_at' => '2026-10-30 12:00:00+00']);
        $this->recommendation($songs[0], $songs[1], $recommended);
        $movie = $this->id();
        $this->writer->insert('movies', ['id' => $movie, 'public_id' => bin2hex(random_bytes(8)), 'library_id' => $library, 'title' => 'Fixture'] + self::STAMPS);
        $this->writer->insert('genre_movie', ['id' => $this->id(), 'genre_id' => $genre, 'movie_id' => $movie]);

        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM libraries WHERE id = ?', [$library]);
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM songs'));
        $user = static fn (string $family, string $id): array => ['family' => $family, 'scope_kind' => 'user', 'scope_id' => $id];
        self::assertEqualsCanonicalizing([
            $user('activity', $listener), $user('activity', $albumListener), $user('activity', $lover),
            $user('playlists', $owner), $user('playlists', $collaborator), $user('recommendations', $recommended),
            ['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library],
            ['family' => 'libraries', 'scope_kind' => 'library', 'scope_id' => $library],
            ['family' => 'admin-media', 'scope_kind' => 'admin', 'scope_id' => '*'],
            ['family' => 'admin-metadata', 'scope_kind' => 'admin', 'scope_id' => '*'],
        ], $this->scopes());
        self::assertSame(10, $this->pendingCount());
    }

    public function testDeletingAnAccountRecordsItsPlaysOnceAndTheCollaboratorsOfItsPlaylists(): void
    {
        $member = $this->user();
        $collaborator = $this->user();
        $album = $this->album($this->library());
        $playlist = $this->playlist($member);
        $this->writer->insert('playlist_collaborators', ['id' => $this->id(), 'playlist_id' => $playlist, 'user_id' => $collaborator] + self::STAMPS);
        for ($place = 0; $place < 3; ++$place) {
            $song = $this->song($album);
            $this->activity($member, 'song', $song);
            $this->writer->insert('song_loves', ['song_id' => $song, 'user_id' => $member, 'loved_at' => '2026-10-30 12:00:00+00']);
            $this->writer->insert('playlist_song', ['id' => $this->id(), 'playlist_id' => $playlist, 'song_id' => $song, 'position' => $place] + self::STAMPS);
        }

        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM users WHERE id = ?', [$member]);
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM media_activities'));
        $recorded = $this->observer->fetchAllKeyValue("SELECT family, count(*) FROM query_change_inbox WHERE family IN ('activity', 'admin-metadata') GROUP BY family ORDER BY family");
        self::assertSame(['activity' => 1, 'admin-metadata' => 1], $recorded);
        foreach ([$member, $collaborator] as $reader) {
            self::assertContains(['family' => 'playlists', 'scope_kind' => 'user', 'scope_id' => $reader], $this->scopes());
        }
    }

    /**
     * A skipped row is lost to its readers unless every parent whose foreign key can change it tells them, in
     * the row's own families or in families that the clients expand to those. A parent that holds the ID of its
     * library tells them from its deleted rows, and any other before they are gone.
     */
    public function testEveryTriggerThatSkipsCascadesHasParentsThatNameItsFamilies(): void
    {
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . '/Fixtures/LiveUpdates/capture-sources.json'), true, flags: JSON_THROW_ON_ERROR);
        $strategies = [];
        foreach ($manifest['parent_cascades'] as $cascade) {
            $strategies[$cascade['child'] . '.' . $cascade['foreign_key']] = $cascade['capture'];
        }
        // A condition that also compares a column skips only the foreign key on that column.
        $skipped = $this->observer->fetchAllAssociative(<<<'SQL'
            SELECT child.relname AS child, parent.relname AS parent, key_column.attname AS foreign_key, definition AS child_trigger,
                (SELECT string_agg(pg_get_triggerdef(own.oid), ' ') FROM pg_trigger own
                 WHERE own.tgrelid = parent.oid AND NOT own.tgisinternal AND pg_get_triggerdef(own.oid) ~ '(BEFORE (DELETE|.* OR DELETE|DELETE OR .*) ON|AFTER DELETE ON .*\{library_id\}.\)$)') AS parent_trigger
            FROM pg_trigger capture
            JOIN pg_class child ON child.oid = capture.tgrelid
            CROSS JOIN LATERAL pg_get_triggerdef(capture.oid) definition
            JOIN pg_constraint reference ON reference.conrelid = child.oid AND reference.contype = 'f'
                AND ((reference.confdeltype = 'c' AND definition LIKE '%DELETE%') OR (reference.confdeltype = 'n' AND definition LIKE '%UPDATE%'))
            JOIN pg_class parent ON parent.oid = reference.confrelid
            JOIN pg_attribute key_column ON key_column.attrelid = child.oid AND key_column.attnum = reference.conkey[1]
            WHERE child.relnamespace = CAST(:schema AS regnamespace) AND NOT capture.tgisinternal AND capture.tgname LIKE 'query_capture_%'
                AND definition LIKE '%pg_trigger_depth() = 0%'
                AND (definition NOT LIKE '%DISTINCT FROM%' OR definition LIKE '%new.' || key_column.attname || '%')
            ORDER BY child.relname, parent.relname
            SQL, ['schema' => $this->schema]);
        self::assertSame([
            'album_loves', 'album_match_states', 'albums', 'artist_album', 'artist_loves', 'artist_song', 'audiobook_files', 'audiobooks',
            'book_files', 'book_loves', 'book_marks', 'book_positions', 'books', 'genre_album', 'genre_movie', 'genre_song',
            'images', 'issue_copies', 'library_file_index', 'listening_positions', 'lyrics', 'media_activities', 'movie_loves', 'movie_video', 'movies', 'page_marks', 'playlist_song',
            'podcast_awaited_subscriptions', 'podcast_episodes', 'podcast_show_choices', 'podcast_shows', 'publication_issues', 'publication_loves', 'publications', 'reading_positions', 'song_loves', 'songs',
        ], array_column($skipped, 'child') |> array_unique(...) |> array_values(...));
        $families = static function (string $trigger): array {
            self::assertSame(1, preg_match("/\\('\\{[^']*\\}', '\\{([^']*)\\}'/", $trigger, $arguments), $trigger);

            return explode(',', $arguments[1]);
        };
        foreach ($skipped as ['child' => $child, 'parent' => $parent, 'foreign_key' => $foreignKey, 'child_trigger' => $childTrigger, 'parent_trigger' => $parentTrigger]) {
            self::assertNotNull($parentTrigger, "$parent is not captured before its deletion, which changes $child.");
            $untold = array_diff($families($childTrigger), self::expanded($families($parentTrigger)));
            self::assertSame([], array_values($untold), "$parent does not reach the readers of $child.");
            self::assertSame('before-parent-delete', $strategies[$child . '.' . $foreignKey], "$child.$foreignKey");
        }
    }

    /** @return iterable<string, array{string}> */
    public static function parentsOfAlbumLinks(): iterable
    {
        yield 'a genre' => ['genre'];
        yield 'an artist' => ['artist'];
    }

    #[DataProvider('parentsOfAlbumLinks')]
    public function testDeletingAParentOfAnAlbumWithoutSongsReachesItsMembersOnce(string $kind): void
    {
        $lover = $this->user();
        $library = $this->library();
        $album = $this->album($library);
        $parent = $kind === 'genre' ? $this->genre() : $this->lovable('artist')[2];
        $this->writer->insert($kind . '_album', ['id' => $this->id(), $kind . '_id' => $parent, 'album_id' => $album] + ($kind === 'artist' ? ['credited_name' => 'Fixture'] : []));
        $this->writer->insert('album_loves', ['album_id' => $album, 'user_id' => $lover, 'loved_at' => '2026-10-30 12:00:00+00']);
        $this->clearInbox();
        $this->writer->executeStatement("DELETE FROM {$kind}s WHERE id = ?", [$parent]);
        $scopes = $this->scopes();
        self::assertContains(['family' => 'activity', 'scope_kind' => 'user', 'scope_id' => $lover], $scopes);
        self::assertContains(['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library], $scopes);
        self::assertSame(count($scopes), $this->pendingCount());
    }

    public function testMovingGenreLinksRecordsEachAudienceOnceAndBothSongs(): void
    {
        [$listener, $owner] = [$this->user(), $this->user()];
        $libraries = [$this->library(), $this->library()];
        $songs = [$this->song($this->album($libraries[0])), $this->song($this->album($libraries[1])), $this->song($this->album($libraries[1]))];
        [$from, $to] = [$this->genre(), $this->genre()];
        $playlist = $this->playlist($owner);
        foreach ([$songs[0], $songs[1]] as $song) {
            $this->writer->insert('genre_song', ['id' => $this->id(), 'genre_id' => $from, 'song_id' => $song]);
        }
        $this->activity($listener, 'song', $songs[0]);
        $this->writer->insert('playlist_song', ['id' => $this->id(), 'playlist_id' => $playlist, 'song_id' => $songs[1], 'position' => 0] + self::STAMPS);
        $audiences = [
            ['family' => 'activity', 'scope_kind' => 'user', 'scope_id' => $listener],
            ['family' => 'recommendations', 'scope_kind' => 'user', 'scope_id' => $listener],
            ['family' => 'playlists', 'scope_kind' => 'playlist', 'scope_id' => $playlist],
            ['family' => 'playlists', 'scope_kind' => 'user', 'scope_id' => $owner],
            ['family' => 'admin-metadata', 'scope_kind' => 'admin', 'scope_id' => '*'],
        ];
        foreach ($libraries as $library) {
            $audiences[] = ['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library];
            $audiences[] = ['family' => 'libraries', 'scope_kind' => 'library', 'scope_id' => $library];
        }

        $this->clearInbox();
        $this->writer->executeStatement('UPDATE genre_song SET genre_id = ? WHERE genre_id = ?', [$to, $from]);
        self::assertEqualsCanonicalizing($audiences, $this->scopes());
        self::assertSame(count($audiences), $this->pendingCount());

        $this->clearInbox();
        $this->writer->executeStatement('UPDATE genre_song SET genre_id = genre_id');
        self::assertSame(0, $this->pendingCount());

        $this->writer->executeStatement('UPDATE genre_song SET song_id = ? WHERE song_id = ?', [$songs[2], $songs[0]]);
        $catalog = array_filter($this->scopes(), static fn (array $scope): bool => $scope['family'] === 'catalog');
        self::assertEqualsCanonicalizing($libraries, array_column($catalog, 'scope_id'));

        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM genre_song WHERE song_id = ?', [$songs[2]]);
        self::assertContains(['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $libraries[1]], $this->scopes());
    }

    public function testDeletingRecommendationsRecordsTheirOwnersAndEveryReaderOfALibraryOnce(): void
    {
        [$reader, $admin, $firstOwner, $secondOwner] = array_map(fn (): string => $this->user(), range(1, 4));
        $this->user();
        $this->writer->executeStatement("UPDATE users SET roles = '[\"ROLE_ADMIN\"]' WHERE id = ?", [$admin]);
        $library = $this->library();
        $this->writer->insert('user_library_access', ['user_id' => $reader, 'library_id' => $library]);
        $album = $this->album($library);
        $songs = [$this->song($album), $this->song($album), $this->song($album)];
        $scopes = static fn (string ...$members): array => [
            ['family' => 'admin-metadata', 'scope_kind' => 'admin', 'scope_id' => '*'],
            ...array_map(static fn (string $member): array => ['family' => 'recommendations', 'scope_kind' => 'user', 'scope_id' => $member], array_values($members)),
        ];
        foreach ([$firstOwner, $secondOwner] as $owner) {
            $this->recommendation($songs[0], $songs[1], $owner);
            $this->recommendation($songs[0], $songs[2], $owner);
        }
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM recommendations');
        self::assertEqualsCanonicalizing($scopes($firstOwner, $secondOwner), $this->scopes());
        self::assertSame(3, $this->pendingCount());

        $this->recommendation($songs[0], $songs[1], null);
        $this->recommendation($songs[1], $songs[2], null);
        $this->recommendation($songs[0], $songs[1], $firstOwner);
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM recommendations');
        self::assertEqualsCanonicalizing($scopes($reader, $admin, $firstOwner), $this->scopes());
        self::assertSame(4, $this->pendingCount());
    }

    public function testPruningJobRecordsIsRecordedOnce(): void
    {
        $jobs = array_map(fn (): string => $this->id(), range(1, 3));
        foreach ($jobs as $job) {
            $this->writer->insert('job_monitors', ['id' => $job, 'job_id' => $job, 'name' => 'Fixture'] + self::STAMPS);
        }
        $administrators = [['family' => 'admin-jobs', 'scope_kind' => 'admin', 'scope_id' => '*']];
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE job_monitors SET retried = true WHERE id = ?', [$jobs[0]]);
        self::assertSame($administrators, $this->scopes());
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM job_monitors');
        self::assertSame($administrators, $this->scopes());
        self::assertSame(1, $this->pendingCount());
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM job_monitors');
        self::assertSame(0, $this->pendingCount());
    }

    /**
     * Whoever reads a shared recommendation reads both its libraries, and the clients read recommendations
     * again when the catalog of one changes. An item of no library has only administrators, whom no catalog
     * scope reaches.
     */
    public function testAChangedItemReachesTheReadersOfItsSharedRecommendationsThroughItsLibrary(): void
    {
        [$reader, $admin, $owner] = [$this->user(), $this->user(), $this->user()];
        $this->writer->executeStatement("UPDATE users SET roles = '[\"ROLE_ADMIN\"]' WHERE id = ?", [$admin]);
        $library = $this->library();
        $this->writer->insert('user_library_access', ['user_id' => $reader, 'library_id' => $library]);
        $song = $this->song($this->album($library));
        [, , $artist] = $this->lovable('artist');
        $this->recommendation($song, $song, null);
        $this->recommendation($song, $song, $owner);
        $this->recommendation($artist, $song, null, 'artist');
        $recommended = fn (): array => array_column(array_filter($this->scopes(), static fn (array $scope): bool => $scope['family'] === 'recommendations'), 'scope_id');

        $this->clearInbox();
        $this->writer->executeStatement("UPDATE songs SET title = 'Renamed' WHERE id = ?", [$song]);
        self::assertContains(['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library], $this->scopes());
        self::assertContains('recommendations', self::expanded(['catalog']));
        self::assertSame([$owner], $recommended(), 'The owner of a personal recommendation can have lost access to the library.');

        $this->clearInbox();
        $this->writer->executeStatement("UPDATE artists SET name = 'Renamed' WHERE id = ?", [$artist]);
        self::assertSame([$admin], $recommended());
    }

    /** The columns are text, and what no catalog row can carry as its ID belongs to no library. */
    public function testASharedRecommendationWithIdsThatAreNoUuidsIsStoredAndReachesTheAdministrators(): void
    {
        [$reader, $admin] = [$this->user(), $this->user()];
        $this->writer->executeStatement("UPDATE users SET roles = '[\"ROLE_ADMIN\"]' WHERE id = ?", [$admin]);
        $library = $this->library();
        $this->writer->insert('user_library_access', ['user_id' => $reader, 'library_id' => $library]);
        $song = $this->song($this->album($library));
        foreach ([['source-older', 'target-older'], ['source-older', $song], [$song, 'target-older']] as [$source, $target]) {
            $this->clearInbox();
            $this->recommendation($source, $target, null);
            self::assertSame([
                ['family' => 'admin-metadata', 'scope_kind' => 'admin', 'scope_id' => '*'],
                ['family' => 'recommendations', 'scope_kind' => 'user', 'scope_id' => $admin],
            ], $this->scopes());
        }
        self::assertSame(3, (int) $this->observer->fetchOne('SELECT count(*) FROM recommendations'));
        $this->writer->executeStatement("UPDATE recommendations SET score = 0.5");
        $this->writer->executeStatement('DELETE FROM recommendations');
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM recommendations'));
    }

    public function testMovingCatalogRowCapturesBothLibraryScopes(): void
    {
        $old = $this->library();
        $new = $this->library();
        $album = $this->album($old);
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE albums SET library_id = ? WHERE id = ?', [$new, $album]);
        $catalog = array_filter($this->scopes(), static fn(array $scope): bool => $scope['family'] === 'catalog');
        self::assertEqualsCanonicalizing([$old, $new], array_column($catalog, 'scope_id'));
    }

    public function testNotificationCommitIsIndependentOfEarlierSourceCommit(): void
    {
        $user = $this->user();
        $this->clearInbox();
        $outboxId = (int) $this->writer->fetchOne("INSERT INTO domain_event_outbox (event_class, event_name, payload, created_at) VALUES ('Event', 'test', '{}'::jsonb, now()) RETURNING id");
        self::assertSame(0, $this->pendingCount());
        $listeners = new EventDispatcher();
        $listeners->addListener(UserRegistered::class, function () use ($user): void {
            $this->notification($user);
            self::assertTrue($this->writer->isTransactionActive());
            self::assertSame(0, $this->pendingCount());
        });
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->writer);
        $manager->method('isOpen')->willReturn(true);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $replayer = new OutboxEventDispatcher($registry, $listeners);
        $event = new UserRegistered(
            \App\Shared\Domain\Model\Uuid::fromString($user),
            PublicId::fromString('bbbbbbbbbbbbbbbbbbbbb'),
            Email::fromString('notification@baander.app'),
            'Notification recipient',
        );
        $replayer->dispatch($event, $outboxId);
        self::assertSame([['family' => 'notifications', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());
        $this->clearInbox();
        $replayer->dispatch($event, $outboxId);
        self::assertSame(0, $this->pendingCount(), 'Receipt replay must not manufacture a second notification change.');
    }

    public function testFileAvailabilityChangesDirtyPlaylistAndRecommendationOwners(): void
    {
        $user = $this->user();
        $library = $this->library();
        $song = $this->song($this->album($library));
        $playlist = $this->playlist($user);
        $this->writer->insert('playlist_song', ['id' => $this->id(), 'playlist_id' => $playlist, 'song_id' => $song, 'position' => 0, 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        $this->writer->insert('recommendations', ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'user_id' => $user, 'source_type' => 'song', 'source_id' => $song, 'target_type' => 'song', 'target_id' => $song, 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        $this->clearInbox();
        $file = $this->id();
        $this->writer->insert('library_file_index', ['id' => $file, 'library_id' => $library, 'path' => '/fixture/' . $song, 'hash' => 'fixture', 'size' => 100, 'extension' => 'flac', 'modified_at' => 1, 'discovered_at' => '2026-10-30 12:00:00+00']);
        foreach (['playlists', 'recommendations'] as $family) {
            self::assertContains(['family' => $family, 'scope_kind' => 'user', 'scope_id' => $user], $this->scopes());
        }
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM library_file_index WHERE id = ?', [$file]);
        foreach (['playlists', 'recommendations'] as $family) {
            self::assertContains(['family' => $family, 'scope_kind' => 'user', 'scope_id' => $user], $this->scopes());
        }
    }

    /** Two files of songs in two playlists, two without a song, and one of another library. */
    public function testDeletedFilesRecordEachAudienceOnce(): void
    {
        [$first, $second] = [$this->library(), $this->library()];
        $users = [$this->user(), $this->user()];
        $songs = [$this->song($this->album($first)), $this->song($this->album($first))];
        $playlists = array_map($this->playlist(...), $users);
        foreach ($playlists as $number => $playlist) {
            $this->writer->insert('playlist_song', ['id' => $this->id(), 'playlist_id' => $playlist, 'song_id' => $songs[$number], 'position' => 0, ...self::STAMPS]);
        }
        $files = [[$first, $songs[0]], [$first, $songs[1]], [$first, 'extra'], [$first, 'booklet'], [$second, 'extra']];
        foreach ($files as [$library, $name]) {
            $this->writer->insert('library_file_index', ['id' => $this->id(), 'library_id' => $library, 'path' => '/fixture/' . $name, 'hash' => 'fixture', 'size' => 100, 'extension' => 'flac', 'modified_at' => 1, 'discovered_at' => self::STAMPS['created_at']]);
        }
        $this->clearInbox();

        $this->writer->executeStatement('DELETE FROM library_file_index');

        $scope = static fn (string $family, string $kind, string $id): array => ['family' => $family, 'scope_kind' => $kind, 'scope_id' => $id];
        $expected = [
            $scope('admin-media', 'admin', '*'),
            ...array_merge(...array_map(static fn (string $library): array => [$scope('catalog', 'library', $library), $scope('libraries', 'library', $library)], [$first, $second])),
            ...array_map(static fn (string $user): array => $scope('playlists', 'user', $user), $users),
            ...array_map(static fn (string $playlist): array => $scope('playlists', 'playlist', $playlist), $playlists),
        ];
        self::assertEqualsCanonicalizing($expected, $this->scopes());
        self::assertSame(count($expected), $this->pendingCount());
    }

    #[TestWith(['audiobooks'])]
    #[TestWith(['books'])]
    #[TestWith(['podcast_shows', 'podcast_episodes', 'show_id'])]
    #[TestWith(['publications', 'publication_issues', 'publication_id'])]
    public function testDeletedTitlesRecordTheReadersOfTheirLibraryOnce(string $table, ?string $child = null, string $parent = ''): void
    {
        $libraries = [$this->library(), $this->library()];
        foreach ([...$libraries, $libraries[0]] as $library) {
            $title = $this->title($table, ['library_id' => $library]);
            if ($child !== null) {
                $this->title($child, ['library_id' => $library, $parent => $title]);
                $this->title($child, ['library_id' => $library, $parent => $title]);
            }
        }

        foreach (array_filter([$child, $table]) as $deleted) {
            $this->clearInbox();
            self::assertGreaterThan(2, $this->writer->executeStatement("DELETE FROM {$deleted}"));
            self::assertEqualsCanonicalizing(
                array_map(static fn (string $library): array => ['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library], $libraries),
                $this->scopes(),
            );
            self::assertSame(2, $this->pendingCount());
        }
    }

    public function testSharedRecommendationHintsRequireBothLibrariesAndKeepPrivateOwners(): void
    {
        $reader = $this->user();
        $partial = $this->user();
        $private = $this->user();
        $admin = $this->user();
        $superAdmin = $this->user();
        $first = $this->library();
        $second = $this->library();
        $source = $this->song($this->album($first));
        $target = $this->song($this->album($second));
        $this->writer->executeStatement("UPDATE users SET roles = '[\"ROLE_ADMIN\"]' WHERE id = ?", [$admin]);
        $this->writer->executeStatement("UPDATE users SET roles = '[\"ROLE_SUPER_ADMIN\"]' WHERE id = ?", [$superAdmin]);
        self::assertEquals(0, $this->observer->fetchOne('SELECT count(*) FROM user_library_access WHERE user_id = ?', [$superAdmin]));
        self::assertEquals(0, $this->observer->fetchOne('SELECT count(*) FROM recommendations WHERE user_id = ?', [$superAdmin]));
        foreach ([[$reader, $first], [$reader, $second], [$partial, $first]] as [$principal, $library]) {
            $this->writer->insert('user_library_access', ['user_id' => $principal, 'library_id' => $library]);
        }
        $this->clearInbox();
        $row = ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'source_type' => 'song', 'source_id' => $source, 'target_type' => 'song', 'target_id' => $target, 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00'];
        $this->writer->insert('recommendations', $row);
        $recommendations = array_filter($this->scopes(), static fn(array $scope): bool => $scope['family'] === 'recommendations');
        self::assertEqualsCanonicalizing([$reader, $admin, $superAdmin], array_column($recommendations, 'scope_id'));
        foreach ($recommendations as $scope) {
            self::assertSame('user', $scope['scope_kind']);
        }
        $this->clearInbox();
        $row['id'] = $this->id();
        $row['public_id'] = bin2hex(random_bytes(8));
        $row['user_id'] = $private;
        $this->writer->insert('recommendations', $row);
        $recommendations = array_filter($this->scopes(), static fn(array $scope): bool => $scope['family'] === 'recommendations');
        self::assertSame([$private], array_column($recommendations, 'scope_id'));
    }

    /** Every changed song asks this for each recommendation that names it, so the cost must not grow with the members. */
    public function testReadersOfASharedRecommendationResolveEachSideOnceWhateverTheMemberCount(): void
    {
        $library = $this->library();
        $readers = array_map(fn(): string => $this->user(), range(1, 12));
        foreach ($readers as $reader) {
            $this->writer->insert('user_library_access', ['user_id' => $reader, 'library_id' => $library]);
        }
        $this->user();
        $this->writer->executeStatement('CREATE SEQUENCE library_lookups');
        $this->writer->executeStatement(<<<SQL
            CREATE OR REPLACE FUNCTION query_live_libraries(route text, row_data jsonb) RETURNS TABLE(scope_id text)
                LANGUAGE plpgsql STABLE AS $$ BEGIN PERFORM nextval('library_lookups'); RETURN QUERY SELECT '{$library}'::text; END $$
            SQL);

        // Read per row, as the capture reads it: PostgreSQL evaluates constant arguments once by itself.
        self::assertEqualsCanonicalizing($readers, $this->writer->fetchFirstColumn(<<<'SQL'
            WITH naming AS MATERIALIZED (SELECT 'song' AS source_type, 'source' AS source_id, 'song' AS target_type, 'target' AS target_id)
            SELECT reader.scope_id FROM naming r CROSS JOIN LATERAL query_live_recommendation_readers(r.source_type, r.source_id, r.target_type, r.target_id) reader
            SQL));
        self::assertSame(2, (int) $this->writer->fetchOne('SELECT last_value FROM library_lookups'));
    }

    public function testReverseCoverReferenceCapturesOwnersBeforeImageDeletion(): void
    {
        $user = $this->user();
        $library = $this->library();
        $album = $this->album($library);
        $song = $this->song($album);
        $image = $this->id();
        $this->writer->insert('images', ['id' => $image, 'public_id' => bin2hex(random_bytes(8)), 'path' => '/fixture/cover.jpg', 'extension' => 'jpg', 'mime_type' => 'image/jpeg', 'size' => 10, 'width' => 10, 'height' => 10, 'imageable_type' => 'album', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        $this->writer->executeStatement('UPDATE albums SET cover_image_id = ? WHERE id = ?', [$image, $album]);
        $this->writer->insert('media_activities', ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'user_id' => $user, 'activity_type' => 'song', 'song_id' => $song, 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM images WHERE id = ?', [$image]);
        self::assertContains(['family' => 'activity', 'scope_kind' => 'user', 'scope_id' => $user], $this->scopes());
        self::assertContains(['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library], $this->scopes());
        self::assertNull($this->observer->fetchOne('SELECT cover_image_id FROM albums WHERE id = ?', [$album]));
    }

    public function testSettingsChangesDirtyPersonalRecommendationOwnersWithoutCopyingValues(): void
    {
        $user = $this->user();
        $library = $this->library();
        $this->writer->insert('user_library_access', ['user_id' => $user, 'library_id' => $library]);
        $this->clearInbox();
        $this->writer->insert('system_settings', ['key' => 'recommendation.fixture', 'value' => '{"secret":"never-in-inbox"}']);
        self::assertContains(['family' => 'recommendations', 'scope_kind' => 'user', 'scope_id' => $user], $this->scopes());
        self::assertStringNotContainsString('never-in-inbox', json_encode($this->observer->fetchAllAssociative('SELECT * FROM query_change_inbox'), JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string}> */
    public static function globalRecommendationChanges(): iterable
    {
        yield 'settings' => ['settings'];
        yield 'job' => ['job'];
    }

    #[DataProvider('globalRecommendationChanges')]
    public function testGlobalRecommendationChangesIncludeInheritedAdministrators(string $source): void
    {
        $admin = $this->user();
        $superAdmin = $this->user();
        $unrelated = $this->user();
        $this->writer->executeStatement("UPDATE users SET roles = '[\"ROLE_ADMIN\"]' WHERE id = ?", [$admin]);
        $this->writer->executeStatement("UPDATE users SET roles = '[\"ROLE_SUPER_ADMIN\"]' WHERE id = ?", [$superAdmin]);
        self::assertEquals(0, $this->observer->fetchOne('SELECT count(*) FROM user_library_access WHERE user_id = ?', [$superAdmin]));
        self::assertEquals(0, $this->observer->fetchOne('SELECT count(*) FROM recommendations WHERE user_id = ?', [$superAdmin]));
        $this->clearInbox();
        match ($source) {
            'settings' => $this->writer->insert('system_settings', ['key' => 'recommendation.fixture', 'value' => '{}']),
            'job' => $this->writer->insert('recommendation_jobs', [
                'id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)),
                'user_id' => null, 'is_full' => true, 'status' => 'pending',
                'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00',
            ]),
            default => throw new \InvalidArgumentException('Unknown recommendation source: ' . $source),
        };
        $recommendations = array_filter($this->scopes(), static fn(array $scope): bool => $scope['family'] === 'recommendations');
        self::assertEqualsCanonicalizing([$admin, $superAdmin], array_column($recommendations, 'scope_id'));
        self::assertNotContains($unrelated, array_column($recommendations, 'scope_id'));
        foreach ($recommendations as $scope) {
            self::assertSame('user', $scope['scope_kind']);
        }
    }

    public function testRejectedPreferenceVersionDoesNotCaptureAndSuccessfulCasDoes(): void
    {
        $user = $this->user();
        $key = 'preferences.audio';
        $this->writer->insert('user_settings', [
            'user_id' => $user,
            'key' => $key,
            'value' => '{"volume":0.5}',
            'version' => 1,
        ]);
        $this->clearInbox();
        $advance = 'UPDATE user_settings SET version = version + 1 WHERE user_id = ? AND key = ? AND version = ?';
        self::assertSame(0, $this->writer->executeStatement($advance, [$user, $key, 9]));
        self::assertSame(0, $this->pendingCount());
        self::assertSame(1, $this->writer->executeStatement($advance, [$user, $key, 1]));
        self::assertSame([['family' => 'preferences', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());
    }

    public function testSeriesSubtitleCaptureIsPrivateTransactionalAndDoesNotDirtyPlayback(): void
    {
        $user = $this->user();
        $other = $this->user();
        $series = $this->id();
        $this->writer->insert('tv_series', [
            'id' => $series, 'public_id' => (new PublicId())->toString(), 'library_id' => $this->library(),
            'folder_path' => 'Subtitle capture', 'name' => 'Subtitle capture',
            'created_at' => '2026-11-29 12:00:00+00', 'updated_at' => '2026-11-29 12:00:00+00',
        ]);
        $row = ['user_id' => $user, 'series_id' => $series, 'mode' => 'off', 'version' => 1,
            'created_at' => '2026-11-29 12:00:00+00', 'updated_at' => '2026-11-29 12:00:00+00'];
        $this->clearInbox();
        $this->writer->beginTransaction();
        $this->writer->insert('member_series_subtitle_preferences', $row);
        self::assertSame(0, $this->pendingCount());
        self::assertSame(1, (int) $this->writer->fetchOne('SELECT count(*) FROM query_change_inbox'));
        $this->writer->rollBack();
        self::assertSame(0, $this->pendingCount());

        $this->writer->insert('member_series_subtitle_preferences', $row);
        self::assertSame([['family' => 'preferences', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());
        $this->clearInbox();
        $this->writer->executeStatement('UPDATE member_series_subtitle_preferences SET updated_at = clock_timestamp()');
        self::assertSame(0, $this->pendingCount());
        $this->writer->executeStatement("UPDATE member_series_subtitle_preferences SET mode = 'inherit', version = version + 1 WHERE user_id = ? AND version = 9", [$user]);
        self::assertSame(0, $this->pendingCount());
        $this->writer->executeStatement("UPDATE member_series_subtitle_preferences SET mode = 'inherit', version = version + 1 WHERE user_id = ? AND version = 1", [$user]);
        self::assertSame([['family' => 'preferences', 'scope_kind' => 'user', 'scope_id' => $user]], $this->scopes());

        $this->writer->insert('member_series_subtitle_preferences', array_replace($row, ['user_id' => $other]));
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM users WHERE id = ?', [$user]);
        $preferences = array_values(array_filter($this->scopes(), static fn (array $scope): bool => $scope['family'] === 'preferences'));
        self::assertSame([['family' => 'preferences', 'scope_kind' => 'user', 'scope_id' => $user]], $preferences);
        self::assertSame(1, (int) $this->observer->fetchOne('SELECT count(*) FROM member_series_subtitle_preferences WHERE user_id = ?', [$other]));
        $this->clearInbox();
        $this->writer->executeStatement('DELETE FROM tv_series WHERE id = ?', [$series]);
        self::assertSame([['family' => 'preferences', 'scope_kind' => 'user', 'scope_id' => $other]], $this->scopes());
    }

    /** @return iterable<string, array{string}> */
    public static function lovedKinds(): iterable
    {
        yield 'a song' => ['song'];
        yield 'an album' => ['album'];
        yield 'an artist' => ['artist'];
        yield 'a movie' => ['movie'];
    }

    /**
     * A love and its removal dirty the member's activity, and so does a change to the loved item,
     * which reaches no member who does not love it.
     */
    #[DataProvider('lovedKinds')]
    public function testLovesAndChangesToALovedItemDirtyTheActivityOfItsMembersAlone(string $kind): void
    {
        $member = $this->user();
        $other = $this->user();
        [$table, $nameColumn, $item] = $this->lovable($kind);
        $activity = ['family' => 'activity', 'scope_kind' => 'user', 'scope_id' => $member];
        $this->clearInbox();

        $this->writer->insert($kind . '_loves', [$kind . '_id' => $item, 'user_id' => $member, 'loved_at' => '2026-12-17 12:00:00+00']);
        self::assertSame([$activity], $this->scopes());
        $this->clearInbox();

        $this->writer->executeStatement("UPDATE {$table} SET {$nameColumn} = 'Renamed' WHERE id = ?", [$item]);
        $scopes = $this->scopes();
        self::assertContains($activity, $scopes);
        self::assertNotContains($other, array_column($scopes, 'scope_id'));
        $this->clearInbox();

        $this->writer->executeStatement("DELETE FROM {$kind}_loves WHERE user_id = ?", [$member]);
        self::assertSame([$activity], $this->scopes());
    }

    public function testCaptureFailureRollsBackTheBusinessWrite(): void
    {
        $user = $this->user();
        $this->clearInbox();
        $this->writer->executeStatement("ALTER TABLE query_change_inbox ADD CONSTRAINT reject_notification_fixture CHECK (family <> 'notifications')");
        try {
            $this->notification($user);
            self::fail('Capture errors must fail the mutation.');
        } catch (DriverException $error) {
            self::assertSame('23514', $error->getSQLState());
            self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM notifications'));
            self::assertSame(0, $this->pendingCount());
        }
    }

    private function id(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    private function user(): string
    {
        $id = $this->id();
        $this->writer->insert('users', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'name' => 'Fixture', 'email' => bin2hex(random_bytes(8)) . '@baander.app', 'password' => 'secret', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        return $id;
    }

    private function notification(string $user): void
    {
        $this->writer->insert('notifications', ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'user_id' => $user, 'category' => 'system', 'event_type' => 'fixture', 'title' => 'Committed', 'body' => 'Body']);
    }

    private function playlist(string $user): string
    {
        $id = $this->id();
        $this->writer->insert('playlists', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'user_id' => $user, 'name' => 'Fixture', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        return $id;
    }

    private function library(): string
    {
        $id = $this->id();
        $this->writer->insert('libraries', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'name' => 'Fixture', 'slug' => bin2hex(random_bytes(8)), 'path' => '/fixture/' . $id, 'type' => 'music', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        return $id;
    }

    /** @param array<string, string> $values beside which each column that needs a value gets one of its type */
    private function title(string $table, array $values): string
    {
        $filling = ['text' => bin2hex(random_bytes(8)), 'jsonb' => '[]', 'boolean' => 'false', 'timestamp with time zone' => 'now', 'date' => 'today'];
        $required = $this->writer->fetchAllKeyValue(
            'SELECT attname, format_type(atttypid, NULL) FROM pg_attribute WHERE attrelid = CAST(? AS regclass) AND attnum > 0 AND NOT attisdropped AND attnotnull AND NOT atthasdef',
            [$table],
        );
        $row = $values + ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8))] + array_map(static fn (string $type): mixed => $filling[$type] ?? 0, $required);
        if ($table === 'podcast_episodes') {
            $row = ['condition' => 'awaited', 'hash' => '', 'date_source' => 'feed'] + $row;
        }
        $this->writer->insert($table, $row);

        return $row['id'];
    }

    private function album(string $library): string
    {
        $id = $this->id();
        $this->writer->insert('albums', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'library_id' => $library, 'title' => 'Fixture', 'type' => 'album', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        return $id;
    }

    private function song(string $album): string
    {
        $id = $this->id();
        $this->writer->insert('songs', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'album_id' => $album, 'title' => 'Fixture', 'path' => '/fixture/' . $id, 'size' => 100, 'mime_type' => 'audio/flac', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);
        return $id;
    }

    private function genre(): string
    {
        $id = $this->id();
        $this->writer->insert('genres', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'name' => 'Genre ' . $id, 'slug' => $id] + self::STAMPS);

        return $id;
    }

    private function image(string $album): void
    {
        $this->writer->insert('images', ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'path' => '/fixture/cover.jpg', 'extension' => 'jpg', 'mime_type' => 'image/jpeg', 'size' => 10, 'width' => 10, 'height' => 10, 'imageable_type' => 'album', 'album_id' => $album] + self::STAMPS);
    }

    private function activity(string $user, string $kind, string $item): void
    {
        $this->writer->insert('media_activities', ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'user_id' => $user, 'activity_type' => $kind, $kind . '_id' => $item] + self::STAMPS);
    }

    private function recommendation(string $source, string $targetSong, ?string $owner, string $sourceType = 'song'): void
    {
        $this->writer->insert('recommendations', ['id' => $this->id(), 'public_id' => bin2hex(random_bytes(8)), 'user_id' => $owner, 'source_type' => $sourceType, 'source_id' => $source, 'target_type' => 'song', 'target_id' => $targetSong] + self::STAMPS);
    }

    /**
     * What the clients read again when these families change.
     *
     * @param list<string> $families
     * @return list<string>
     */
    private static function expanded(array $families): array
    {
        // The web client's census compares this list with the families it expands.
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . '/Fixtures/LiveUpdates/capture-sources.json'), true, flags: JSON_THROW_ON_ERROR);
        $dependents = $manifest['client_dependencies'];
        do {
            $known = count($families);
            foreach ($families as $family) {
                $families = array_values(array_unique([...$families, ...$dependents[$family] ?? []]));
            }
        } while (count($families) > $known);

        return $families;
    }

    /** @return array{string, string, string} a stored item of the kind: its table, its name column and its ID */
    private function lovable(string $kind): array
    {
        if ($kind === 'song') {
            return ['songs', 'title', $this->song($this->album($this->library()))];
        }
        if ($kind === 'album') {
            return ['albums', 'title', $this->album($this->library())];
        }
        $id = $this->id();
        if ($kind === 'artist') {
            $this->writer->insert('artists', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'name' => 'Fixture', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);

            return ['artists', 'name', $id];
        }
        $this->writer->insert('movies', ['id' => $id, 'public_id' => bin2hex(random_bytes(8)), 'library_id' => $this->library(), 'title' => 'Fixture', 'created_at' => '2026-10-30 12:00:00+00', 'updated_at' => '2026-10-30 12:00:00+00']);

        return ['movies', 'title', $id];
    }

    private function clearInbox(): void
    {
        $this->writer->executeStatement('DELETE FROM query_change_inbox');
    }

    /** @phpstan-impure */
    private function pendingCount(): int
    {
        return (int) $this->observer->fetchOne('SELECT count(*) FROM query_change_inbox');
    }

    /**
     * @return list<array{family: string, scope_kind: string, scope_id: string}>
     * @phpstan-impure
     */
    private function scopes(): array
    {
        return $this->observer->fetchAllAssociative('SELECT DISTINCT family, scope_kind, scope_id FROM query_change_inbox ORDER BY family, scope_kind, scope_id');
    }
}
