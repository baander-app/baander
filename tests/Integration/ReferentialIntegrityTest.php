<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;

/**
 * Every column that refers to another row has a foreign key and an index that leads with it.
 *
 * Reads the catalog of the fully migrated disposable PostgreSQL database. A reference column
 * is one named `*_id` or `*_uuid` (other than the row's own `public_id`).
 */
final class ReferentialIntegrityTest extends TestCase
{
    use OwnershipPersistenceHarness;

    /** Reference-like columns without a foreign key, and why. */
    private const UNCONSTRAINED = [
        'administrator_actions.subject_public_id' => 'the party, room or person that the action column names; the record outlives it',
        'audio_rendition_runtime.worker_boot_id' => 'validated supervisor boot token; mutable deployment leases do not model individual worker launches',
        'audio_rendition_runtime.worker_id' => 'worker role label within a launch, not a row identifier',
        'album_match_states.claim_id' => 'the match claim\'s own identifier, which the queue run holding the claim chose',
        'albums.discogs_id' => 'external Discogs identifier',
        'albums.spotify_id' => 'external Spotify identifier',
        'artists.discogs_id' => 'external Discogs identifier',
        'artists.spotify_id' => 'external Spotify identifier',
        'devices.device_id' => 'client-generated device identifier, unique per user',
        'disc_menu_sessions.client_id' => 'stable client-session identity of the player that opened the menu, the request identity its transcode jobs carry, not a referenced row',
        'disc_menu_sessions.video_public_id' => 'copy of videos.public_id; video_id carries the foreign key',
        'domain_event_outbox_delivery.notification_id' => 'delivery deduplication key that outlives the notification',
        'episode_person_credits.provider_credit_id' => 'external TMDB credit identifier',
        'eq_device_profiles.device_id' => 'client-reported device label',
        'eq_profile_recoveries.profile_public_id' => 'saved profile identity retained after deletion so a recovery retry cannot recreate the profile',
        'job_monitors.job_id' => 'Messenger message identifier',
        'job_monitors.job_uuid' => 'Messenger message identifier',
        'libraries.claim_id' => 'the library claim\'s own identifier, which the scan or delete holding the claim carries',
        'listening_sessions.active_device_id' => 'browser device token scoped to its user, distinct from the device primary key',
        'lyrics.lrclib_id' => 'external LRCLIB identifier',
        'media_slot_holders.boot_id' => 'validated supervisor boot token of the media worker launch that holds the slot; mutable deployment leases do not model individual worker launches',
        'media_slot_holders.client_id' => 'native media slot the child holds, an identity of the native client pool, not a referenced row',
        'media_slot_holders.session_id' => 'transcode session the child serves; job cleanup deletes session and runtime rows while the child may still hold its slot',
        'media_slot_holders.worker_id' => 'worker role label within a launch, not a row identifier',
        'movie_collections.tmdb_collection_id' => 'external TMDB identifier',
        'movie_person_credits.provider_credit_id' => 'external TMDB credit identifier',
        'movies.imdb_id' => 'external IMDb identifier',
        'movies.provider_id' => 'external movie identifier within its matched provider',
        'movies.tmdb_collection_id' => 'external TMDB identifier; movie_collections is not populated',
        'movies.tmdb_id' => 'external TMDB identifier',
        'oauth_access_tokens.chain_id' => 'token chain identifier with no chain table',
        'oauth_access_tokens.token_id' => 'the token\'s own OAuth identifier',
        'oauth_auth_codes.chain_id' => 'the token chain a redeemed code started; token chain identifier with no chain table',
        'oauth_auth_codes.code_id' => 'the SHA-256 hash of the code\'s own OAuth identifier',
        'oauth_pushed_authorization_requests.request_id' => 'the pushed request\'s own OAuth identifier, carried in its request URI',
        'oauth_refresh_tokens.chain_id' => 'token chain identifier with no chain table',
        'oauth_refresh_tokens.token_id' => 'the SHA-256 hash of the token\'s own OAuth identifier',
        'oauth_token_metadata.session_id' => 'client-reported session identifier',
        'offline_downloads.request_id' => 'client-generated request identity scoped to its member, which a repeated download request carries',
        'page_picture_batches.worker_boot_id' => 'validated supervisor boot token; mutable deployment leases do not model individual worker launches',
        'page_picture_batches.worker_id' => 'worker role label within a launch, not a row identifier',
        'pairing_sessions.server_public_id' => 'copy of server_instances.public_id; server_id carries the foreign key',
        'party_command_receipts.request_id' => 'caller-generated command replay identity scoped to its party',
        'party_participants.audio_profile_id' => 'identifier within the video\'s probe data',
        'party_participants.subtitle_track_id' => 'identifier within the video\'s probe data',
        'passkeys.credential_id' => 'the credential\'s own WebAuthn identifier',
        'person_external_ids.external_id' => 'external provider identifier within its namespace',
        'person_identifier_blocks.external_id' => 'external provider identifier an operator detached; no Person owns it',
        'playback_commands.attempt_id' => 'coordinator-generated attempt identity shared by related commands, with no attempt table',
        'playback_commands.request_id' => 'caller-generated command replay identity scoped to its listening session',
        'playback_destination_incarnations.tab_id' => 'browser-generated tab identity retained for local recovery, not a database row',
        'playback_destination_incarnations.page_id' => 'browser-generated identity of one loaded document, never stored by the page, with no page table',
        'playback_destinations.device_id' => 'browser-generated device token scoped to its user, distinct from the device primary key',
        'playback_destinations.endpoint_id' => 'browser-generated endpoint identity scoped to its device, with no endpoint table',
        'playback_transfers.request_id' => 'caller-generated transfer replay identity scoped to its listening session',
        'push_subscriptions.chain_id' => 'the sign-in that a browser subscribed in; token chain identifier with no chain table',
        'query_change_inbox.scope_id' => 'polymorphic with scope_kind; includes global wildcard and deletion invalidations that outlive the referenced row',
        'query_change_inbox.transaction_id' => 'the ID that PostgreSQL gave the recording transaction',
        'query_scope_revision.scope_id' => 'polymorphic with scope_kind; durable revision identity includes global wildcard and deleted scopes',
        'radio_stations.external_id' => 'external station directory identifier',
        'receiver_playback_grants.media_public_id' => 'copy of the public_id of the song or video that media_kind names; a grant expires, and delivery finds the item again',
        'recommendations.source_id' => 'polymorphic with source_type',
        'recommendations.target_id' => 'polymorphic with target_type',
        'scheduler_occurrence_executions.attempt_id' => 'the attempt\'s own identifier',
        'scheduler_occurrence_executions.deployment_boot_id' => 'worker boot identifier with no table',
        'scheduler_occurrences.job_id' => 'occurrences keep their history after the schedule is deleted',
        'scheduler_occurrences.job_public_id' => 'immutable public job identity snapshot retained after schedule deletion',
        'series_person_credits.provider_credit_id' => 'external TMDB credit identifier',
        'songs.discogs_id' => 'external Discogs identifier',
        'songs.spotify_id' => 'external Spotify identifier',
        'transcode_control_receipts.request_id' => 'caller-generated control replay identity scoped to its playback session',
        'transcode_jobs.request_id' => 'stable client-session identity shared across its quality ladder and admissions, not a referenced row',
        'transcode_runtime_state.request_id' => 'stable client-session identity shared across its quality ladder and admissions, not a referenced row',
        'transcode_runtime_state.worker_boot_id' => 'validated supervisor boot token; mutable deployment leases do not model individual worker launches',
        'transcode_runtime_state.worker_id' => 'worker role label within a launch, not a row identifier',
        'tv_episodes.provider_id' => 'external episode identifier within its series provider',
        'tv_series.provider_id' => 'external series identifier within its provider',
        'video_match_states.claim_id' => 'lease token generated by the video match worker',
        'watched_mark_moves.operation_id' => 'primary key of the replay receipt for a watched-mark move',
        'webhook_delivery_logs.notification_id' => 'delivery history that outlives the notification',
        'worker_deployment_boots.boot_id' => 'boot journal identity at the root of the deployment lifecycle',
        'worker_deployment_boots.daemon_id' => 'external Docker daemon identifier recorded by the boot journal',
        'worker_deployment_containers.container_id' => 'Docker container identifier',
        'worker_deployment_leases.owner_boot_id' => 'lease owner token retained independently of boot journal references; admission checks the matching boot',
    ];

    /** Foreign keys whose rows are found without an index that leads with all their columns, and why. */
    private const UNINDEXED = [
        'fk_companion_associations_device_id_user_id' => 'the unique constraint on device_id finds the single referencing row',
        'fk_scheduler_occurrence_executions_occurrence_id_job_id' => 'the primary key on occurrence_id finds the single referencing row',
        'fk_worker_deployment_creations_namespace_boot_id_daemon_id' => 'the namespace and boot primary key prefix finds at most the two checked control and execution units',
        'fk_worker_deployment_retirements_binding' => 'the namespace, boot and unit primary key finds the single referencing row before checking daemon and container identity',
    ];

    /** ON DELETE rules chosen by the referential integrity audit. */
    private const RULES = [
        'fk_oauth_clients_user_id' => 'CASCADE',
        'fk_pairing_sessions_server_id' => 'CASCADE',
        'fk_party_events_session_id' => 'CASCADE',
        'fk_party_events_user_id' => 'CASCADE',
        'fk_radio_sessions_active_station_id' => 'SET NULL',
        'fk_recommendation_jobs_original_job_id' => 'SET NULL',
        'fk_recommendation_jobs_user_id' => 'SET NULL',
        'fk_starred_stations_station_id' => 'CASCADE',
        'fk_transcode_jobs_video_id' => 'CASCADE',
        'fk_transcode_jobs_owner_user_id' => 'CASCADE',
        'fk_transcode_control_receipts_session_id' => 'CASCADE',
        'fk_transcode_sessions_video_id' => 'CASCADE',
        'fk_user_settings_user_id' => 'CASCADE',
    ];

    /** Deleting a user deletes their OAuth tokens and codes. */
    private const OAUTH_RULES = [
        'fk_oauth_access_tokens_user_id' => 'CASCADE',
        'fk_oauth_auth_codes_user_id' => 'CASCADE',
        'fk_oauth_device_codes_user_id' => 'CASCADE',
    ];

    /** Deleting media leaves the party's queued item in place without it. */
    private const PARTY_MEDIA_RULES = [
        'fk_party_items_song_id' => 'SET NULL',
        'fk_party_items_video_id' => 'SET NULL',
    ];

    /** Deleting a party or its item keeps the playbacks started for it, without the party. */
    private const PARTY_PLAYBACK_RULES = [
        'fk_transcode_jobs_party_id' => 'SET NULL',
        'fk_transcode_jobs_party_item_id' => 'SET NULL',
        'fk_transcode_sessions_party_id' => 'SET NULL',
        'fk_transcode_sessions_party_item_id' => 'SET NULL',
    ];

    /** A reset token ends with its user. */
    private const PASSWORD_RESET_RULES = [
        'fk_password_reset_tokens_user_id' => 'CASCADE',
    ];

    /** A verification token ends with its user. */
    private const EMAIL_VERIFICATION_RULES = [
        'fk_email_verification_tokens_user_id' => 'CASCADE',
    ];

    /** A saved play queue ends with its member; its songs are a list of IDs without a key. */
    private const SAVED_PLAY_QUEUE_RULES = [
        'fk_saved_play_queues_user_id' => 'CASCADE',
    ];

    /** A record of an administrator action outlives both accounts, and no longer names them. */
    private const ADMINISTRATOR_ACTION_RULES = [
        'fk_administrator_actions_actor_user_id' => 'SET NULL',
        'fk_administrator_actions_affected_user_id' => 'SET NULL',
    ];

    /** A love ends with its item and with its member. */
    private const LOVE_RULES = [
        'fk_album_loves_album_id' => 'CASCADE',
        'fk_album_loves_user_id' => 'CASCADE',
        'fk_artist_loves_artist_id' => 'CASCADE',
        'fk_artist_loves_user_id' => 'CASCADE',
        'fk_book_loves_book_id' => 'CASCADE',
        'fk_book_loves_user_id' => 'CASCADE',
        'fk_movie_loves_movie_id' => 'CASCADE',
        'fk_movie_loves_user_id' => 'CASCADE',
        'fk_publication_loves_publication_id' => 'CASCADE',
        'fk_publication_loves_user_id' => 'CASCADE',
        'fk_song_loves_song_id' => 'CASCADE',
        'fk_song_loves_user_id' => 'CASCADE',
    ];

    /** A rating ends with its item and with its member. */
    private const RATING_RULES = [
        'fk_album_ratings_album_id' => 'CASCADE',
        'fk_album_ratings_user_id' => 'CASCADE',
        'fk_artist_ratings_artist_id' => 'CASCADE',
        'fk_artist_ratings_user_id' => 'CASCADE',
        'fk_song_ratings_song_id' => 'CASCADE',
        'fk_song_ratings_user_id' => 'CASCADE',
    ];

    private const DOWNLOAD_RULES = [
        'fk_download_estimates_user_id' => 'CASCADE',
        'fk_download_presets_device_public_id_user_id' => 'CASCADE',
        'fk_download_presets_user_id' => 'CASCADE',
        'fk_offline_downloads_device_public_id_user_id' => 'CASCADE',
        'fk_offline_downloads_user_id' => 'CASCADE',
        'fk_offline_downloads_video_id' => 'SET NULL',
    ];

    public function testEveryReferenceColumnHasAForeignKeyOrADocumentedReason(): void
    {
        $columns = $this->manager->getConnection()->fetchAllKeyValue(<<<'SQL'
            SELECT t.relname || '.' || a.attname,
                   EXISTS (SELECT 1 FROM pg_constraint c
                            WHERE c.contype = 'f' AND c.conrelid = t.oid AND a.attnum = ANY (c.conkey))::int
              FROM pg_attribute a
              JOIN pg_class t ON t.oid = a.attrelid
             WHERE t.relnamespace = current_schema()::regnamespace AND t.relkind = 'r'
               AND a.attnum > 0 AND NOT a.attisdropped
               AND t.relname <> 'doctrine_migration_versions'
             ORDER BY 1
            SQL);

        $violations = [];
        foreach ($columns as $column => $constrained) {
            [, $name] = explode('.', $column);
            $reference = (str_ends_with($name, '_id') && $name !== 'public_id') || str_ends_with($name, '_uuid');
            if (!$reference) {
                continue;
            }
            if ((bool) $constrained === isset(self::UNCONSTRAINED[$column])) {
                $violations[] = $column . ($constrained ? ': has a foreign key but is listed as unconstrained' : ': no foreign key');
            }
        }

        foreach (array_keys(self::UNCONSTRAINED) as $column) {
            if (!array_key_exists($column, $columns)) {
                $violations[] = $column . ': listed as unconstrained but does not exist';
            }
        }

        self::assertSame([], $violations);
    }

    /** An index without the rows whose first column is null serves too: a key with a null refers to nothing. */
    public function testEveryForeignKeyHasAnIndexLeadingWithItsColumns(): void
    {
        $unindexed = $this->manager->getConnection()->fetchFirstColumn(<<<'SQL'
            SELECT c.conname
              FROM pg_constraint c
              JOIN pg_class t ON t.oid = c.conrelid
             WHERE c.contype = 'f' AND t.relnamespace = current_schema()::regnamespace
               AND NOT EXISTS (
                   SELECT 1 FROM pg_index i
                    WHERE i.indrelid = c.conrelid
                      AND (i.indpred IS NULL OR pg_get_expr(i.indpred, i.indrelid) = '(' || pg_get_indexdef(i.indexrelid, 1, false) || ' IS NOT NULL)')
                      AND i.indnkeyatts >= cardinality(c.conkey)
                      AND (i.indkey::int2[])[0:cardinality(c.conkey) - 1] @> c.conkey
                      AND (i.indkey::int2[])[0:cardinality(c.conkey) - 1] <@ c.conkey)
             ORDER BY 1
            SQL);

        self::assertSame(array_keys(self::UNINDEXED), $unindexed);
    }

    public function testForeignKeysChosenByTheAuditHaveTheirDeleteRules(): void
    {
        $expected = [...self::RULES, ...self::OAUTH_RULES, ...self::PARTY_MEDIA_RULES, ...self::PARTY_PLAYBACK_RULES, ...self::PASSWORD_RESET_RULES, ...self::EMAIL_VERIFICATION_RULES, ...self::LOVE_RULES, ...self::RATING_RULES, ...self::SAVED_PLAY_QUEUE_RULES, ...self::ADMINISTRATOR_ACTION_RULES, ...self::DOWNLOAD_RULES];
        ksort($expected);
        $rules = $this->manager->getConnection()->fetchAllKeyValue(<<<'SQL'
            SELECT conname, CASE confdeltype WHEN 'c' THEN 'CASCADE' WHEN 'n' THEN 'SET NULL'
                   WHEN 'r' THEN 'RESTRICT' WHEN 'a' THEN 'NO ACTION' ELSE confdeltype::text END
              FROM pg_constraint
             WHERE contype = 'f' AND conname IN (:names)
             ORDER BY 1
            SQL, ['names' => array_keys($expected)], ['names' => ArrayParameterType::STRING]);

        ksort($rules);
        self::assertSame($expected, $rules);
    }

    public function testDeletingAUserRemovesTheirSettingsAndTokens(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        foreach ([$owner, $other] as $user) {
            $this->manager->getConnection()->insert('user_settings', [
                'user_id' => $user->toString(),
                'key' => 'preferences.theme_mood',
                'value' => '"dark"',
                'updated_at' => '2026-10-06 12:00:00+00',
            ]);
            // Keyed by user_id, so the table has no id column for insert() to fill.
            $this->manager->getConnection()->insert('password_reset_tokens', [
                'user_id' => $user->toString(),
                'token_hash' => hash('sha256', $user->toString()),
                'created_at' => '2026-10-06 12:00:00+00',
                'expires_at' => '2026-10-06 13:00:00+00',
            ]);
            $this->manager->getConnection()->insert('email_verification_tokens', [
                'user_id' => $user->toString(),
                'email' => 'verify-' . $user->toString() . '@baander.app',
                'token_hash' => hash('sha256', 'verify-' . $user->toString()),
                'created_at' => '2026-10-06 12:00:00+00',
                'expires_at' => '2026-10-07 12:00:00+00',
            ]);
        }

        $this->deleteUser($owner);

        foreach (['user_settings', 'password_reset_tokens', 'email_verification_tokens'] as $table) {
            self::assertSame(0, $this->countOwnedRows($table, 'user_id', $owner), $table);
            self::assertSame(1, $this->countOwnedRows($table, 'user_id', $other), $table);
        }
    }

    public function testDeletingAUserRemovesTheirAccessTokensWithTheirRefreshTokensAndMetadata(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $client = $this->createClient();
        $tokens = [];
        foreach ([$owner, $other] as $user) {
            $tokens[] = $this->createAccessToken($client, $user);
        }

        $this->deleteUser($owner);

        self::assertSame(0, $this->countOwnedRows('oauth_access_tokens', 'user_id', $owner));
        self::assertSame(0, $this->countOwnedRows('oauth_refresh_tokens', 'access_token_id', $tokens[0]));
        self::assertSame(0, $this->countOwnedRows('oauth_token_metadata', 'token_id', $tokens[0]));
        self::assertSame(1, $this->countOwnedRows('oauth_access_tokens', 'user_id', $other));
        self::assertSame(1, $this->countOwnedRows('oauth_refresh_tokens', 'access_token_id', $tokens[1]));
        self::assertSame(1, $this->countOwnedRows('oauth_token_metadata', 'token_id', $tokens[1]));
    }

    public function testDeletingAUserRemovesTheirAuthCodesAndApprovedDeviceCodes(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $client = $this->createClient();
        foreach ([$owner, $other] as $user) {
            $this->createAuthCode($client, $user);
            $this->createDeviceCode($client, $user);
        }
        // Device codes are bound to a user only on approval.
        $pending = $this->createDeviceCode($client);
        $denied = $this->createDeviceCode($client, denied: true);

        $this->deleteUser($owner);

        foreach (['oauth_auth_codes', 'oauth_device_codes'] as $table) {
            self::assertSame(0, $this->countOwnedRows($table, 'user_id', $owner), $table);
            self::assertSame(1, $this->countOwnedRows($table, 'user_id', $other), $table);
        }
        foreach ([$pending, $denied] as $code) {
            self::assertSame(1, $this->countOwnedRows('oauth_device_codes', 'id', $code));
        }
    }

    public function testDeletingAVideoRemovesItsTranscodeJobsAndTheirSessions(): void
    {
        $viewer = $this->createUser();
        $deleted = $this->createVideo();
        $kept = $this->createVideo();
        $jobs = [];
        foreach ([$deleted, $kept] as $video) {
            $jobs[] = $job = $this->insert('transcode_jobs', [
                'request_id' => Uuid::generate()->toString(),
                'video_id' => $video->toString(),
                'public_id' => (new PublicId())->toString(),
                'quality_tier_name' => '1080p',
                'created_at' => '2026-10-06 12:00:00+00',
                'updated_at' => '2026-10-06 12:00:00+00',
            ]);
            $this->insert('transcode_sessions', [
                'user_id' => $viewer->toString(),
                'job_id' => $job->toString(),
                'video_id' => $video->toString(),
                'public_id' => (new PublicId())->toString(),
                'created_at' => '2026-10-06 12:00:00+00',
                'updated_at' => '2026-10-06 12:00:00+00',
            ]);
        }

        $this->manager->getConnection()->executeStatement('DELETE FROM videos WHERE id = :id', ['id' => $deleted->toString()]);

        self::assertSame(0, $this->countOwnedRows('transcode_jobs', 'video_id', $deleted));
        self::assertSame(0, $this->countOwnedRows('transcode_sessions', 'video_id', $deleted));
        self::assertSame(0, $this->countOwnedRows('transcode_sessions', 'job_id', $jobs[0]));
        self::assertSame(1, $this->countOwnedRows('transcode_jobs', 'video_id', $kept));
        self::assertSame(1, $this->countOwnedRows('transcode_sessions', 'job_id', $jobs[1]));
    }

    public function testDeletingAVideoKeepsItsPartiesWithTheirMembersAndInvitations(): void
    {
        $guest = $this->createUser();
        $deleted = $this->createVideo();
        $kept = $this->createVideo();
        $sessions = new SyncedPartySessionRepository($this->manager);
        $items = new PartyItemRepository($this->manager);
        $participants = new PartyParticipantRepository($this->manager);
        $invitations = new PartyInvitationRepository($this->manager);
        $party = SyncedPartySession::create($this->createUser(), PartyKind::WatchParty);
        $sessions->save($party);
        foreach ([$deleted, $kept] as $position => $video) {
            $items->save(PartyItem::queue($party, MediaKind::Video, $video, $guest, $position));
        }
        $participants->save(PartyParticipant::join($guest, $party->getId()));
        $invitations->save(PartyInvitation::issue($guest, $party->getId()));
        $this->manager->clear();

        $this->manager->getConnection()->executeStatement('DELETE FROM videos WHERE id = :id', ['id' => $deleted->toString()]);

        self::assertSame(1, $this->countOwnedRows('party_sessions', 'id', $party->getId()));
        self::assertSame(2, $this->countOwnedRows('party_items', 'session_id', $party->getId()));
        self::assertSame(0, $this->countOwnedRows('party_items', 'video_id', $deleted));
        self::assertSame(1, $this->countOwnedRows('party_items', 'video_id', $kept));
        self::assertSame(1, $this->countOwnedRows('party_participants', 'session_id', $party->getId()));
        self::assertSame(1, $this->countOwnedRows('party_invitations', 'session_id', $party->getId()));
    }

    public function testDeletingAStarredStationRemovesItsStarsAndStopsPointingRadioSessionsAtIt(): void
    {
        $listener = $this->createUser();
        $source = $this->insert('radio_sources', [
            'public_id' => (new PublicId())->toString(),
            'name' => 'Integrity source',
            'type' => 'radio-browser',
            'sync_url' => 'https://radio.baander.app',
            'created_at' => '2026-10-06 12:00:00+00',
            'updated_at' => '2026-10-06 12:00:00+00',
        ]);
        $stations = [];
        foreach (['deleted', 'kept'] as $name) {
            $stations[] = $station = $this->insert('radio_stations', [
                'public_id' => (new PublicId())->toString(),
                'source_id' => $source->toString(),
                'external_id' => 'integrity-' . $name,
                'name' => 'Station ' . $name,
                'country' => 'DK',
                'created_at' => '2026-10-06 12:00:00+00',
                'updated_at' => '2026-10-06 12:00:00+00',
            ]);
            $this->insert('starred_stations', [
                'user_id' => $listener->toString(),
                'station_id' => $station->toString(),
                'starred_at' => '2026-10-06 12:00:00+00',
            ]);
        }
        $session = $this->insert('radio_sessions', [
            'user_id' => $listener->toString(),
            'active_station_id' => $stations[0]->toString(),
            'created_at' => '2026-10-06 12:00:00+00',
            'updated_at' => '2026-10-06 12:00:00+00',
        ]);

        $connection = $this->manager->getConnection();
        $connection->executeStatement('DELETE FROM radio_stations WHERE id = :id', ['id' => $stations[0]->toString()]);

        self::assertSame(0, $this->countOwnedRows('starred_stations', 'station_id', $stations[0]));
        self::assertSame(1, $this->countOwnedRows('starred_stations', 'station_id', $stations[1]));
        self::assertSame(
            [['user_id' => $listener->toString(), 'active_station_id' => null]],
            $connection->fetchAllAssociative('SELECT user_id, active_station_id FROM radio_sessions WHERE id = :id', ['id' => $session->toString()]),
        );
    }

    /** @param array<string, string> $columns */
    private function createClient(array $columns = []): Uuid
    {
        return $this->insert('oauth_clients', [
            'public_id' => (new PublicId())->toString(),
            'name' => 'Integrity client',
            'redirect' => '["https://app.baander.app/callback"]',
            'created_at' => '2026-10-07 12:00:00+00',
            'updated_at' => '2026-10-07 12:00:00+00',
            ...$columns,
        ]);
    }

    /** An access token with one refresh token and its metadata. */
    private function createAccessToken(Uuid $client, Uuid $user): Uuid
    {
        $times = ['created_at' => '2026-10-07 12:00:00+00', 'updated_at' => '2026-10-07 12:00:00+00'];
        $token = $this->insert('oauth_access_tokens', [
            'token_id' => bin2hex(random_bytes(16)),
            'client_id' => $client->toString(),
            'user_id' => $user->toString(),
            'grant_type' => 'authorization_code',
            'credential_epoch' => '0',
            ...$times,
        ]);
        $this->insert('oauth_refresh_tokens', ['token_id' => bin2hex(random_bytes(16)), 'access_token_id' => $token->toString(), 'credential_epoch' => '0', 'chain_expires_at' => '2027-01-01 00:00:00+00', ...$times]);
        $this->insert('oauth_token_metadata', ['token_id' => $token->toString(), ...$times]);

        return $token;
    }

    private function createAuthCode(Uuid $client, Uuid $user): Uuid
    {
        return $this->insert('oauth_auth_codes', [
            'code_id' => bin2hex(random_bytes(16)),
            'client_id' => $client->toString(),
            'user_id' => $user->toString(),
            'redirect_uri' => 'https://app.baander.app/callback',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256',
            'dpop_jkt' => 'NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs',
            'credential_epoch' => '0',
            'created_at' => '2026-10-07 12:00:00+00',
            'updated_at' => '2026-10-07 12:00:00+00',
        ]);
    }

    /** A device code approved by $user, or a pending or denied one without a user. */
    private function createDeviceCode(Uuid $client, ?Uuid $user = null, bool $denied = false): Uuid
    {
        return $this->insert('oauth_device_codes', [
            'device_code' => bin2hex(random_bytes(16)),
            'user_code' => random_bytes(4) |> bin2hex(...) |> strtoupper(...),
            'client_id' => $client->toString(),
            'verification_uri' => 'https://app.baander.app/device',
            'user_id' => $user?->toString(),
            'approved' => $user !== null ? 'true' : 'false',
            'denied' => $denied ? 'true' : 'false',
            'created_at' => '2026-10-07 12:00:00+00',
            'updated_at' => '2026-10-07 12:00:00+00',
        ]);
    }

    /** @param array<string, string> $row */
    private function insert(string $table, array $row): Uuid
    {
        $id = Uuid::generate();
        $this->manager->getConnection()->insert($table, ['id' => $id->toString(), ...$row]);

        return $id;
    }
}
