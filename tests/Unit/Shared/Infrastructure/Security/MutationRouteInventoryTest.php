<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Security;

use App\Tests\Integration\CatalogMutationFirewallTest;
use App\Tests\Integration\PlaylistMutationFirewallTest;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Loader\AttributeFileLoader;
use Symfony\Component\Routing\Loader\Psr4DirectoryLoader;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Every API route that accepts a method other than GET or HEAD is either owned by another
 * suite, named here with that suite or the reason, or has its rows in the catalog or the
 * playlist mutation matrix. A new mutation route fails this test until it is placed, so the
 * release evidence those matrices give stays complete after the next route lands.
 *
 * The routes come from `config/routes.yaml` through the routing component's own loaders;
 * compiling the container would exceed the unit suite's memory budget.
 */
final class MutationRouteInventoryTest extends TestCase
{
    private const string API_PREFIX = '/api/';
    private const string PLAYLIST_SUITE = 'App\Tests\Integration\PlaylistMutationFirewallTest';

    /**
     * Mutation routes with rows in another suite or outside the catalog, library and playlist
     * surface, by the suite or the reason. Names are exact: a route added to any of these
     * areas is placed here by hand or gets matrix rows.
     */
    private const array EXCLUDED = [
        'artist mutations, ArtistMutationFirewallTest' => [
            'artist_store', 'artist_update', 'artist_destroy',
            'artist_add_song', 'artist_remove_song', 'artist_update_song_role',
            'artist_add_album', 'artist_remove_album', 'artist_update_album_role',
        ],
        'lyrics, LyricsFirewallTest' => ['lyrics_apply', 'lyrics_song_lyrics_fetch', 'admin_lyrics_bulk_fetch'],
        'MusicBrainz match apply, MusicBrainzMatchFirewallTest' => ['admin_metadata_match_apply'],
        'audiobook corrections, AudiobookCorrectionTest' => [
            'admin_audiobook_correct', 'admin_audiobook_join', 'admin_audiobook_split', 'admin_audiobook_cover_set',
        ],
        'podcast corrections, PodcastCorrectionTest' => ['admin_podcast_show_correct', 'admin_podcast_show_cover_set', 'admin_podcast_episode_correct'],
        'reading corrections, ReadingCorrectionTest' => [
            'admin_reading_publication_rename', 'admin_reading_issue_correct', 'admin_reading_issue_join', 'admin_reading_issue_separate',
        ],
        'book corrections, BookCorrectionTest' => ['admin_book_correct', 'admin_book_join', 'admin_book_separate'],
        'places in books, BookPositionTest' => ['book_position', 'book_read'],
        'loves of books, BookCatalogTest' => ['member_book_love_set', 'member_book_love_remove'],
        'marks in books, BookMarkTest' => ['book_bookmark_set', 'book_highlight_add', 'book_mark_change', 'book_mark_remove'],
        'listening positions, ListeningPositionTest' => ['audiobook_position', 'audiobook_finished', 'audiobook_speed'],
        'podcast positions, EpisodePositionTest' => ['podcast_episode_position', 'podcast_episode_finished'],
        'podcast choices, MemberPodcastTest' => ['podcast_show_messages', 'podcast_show_order', 'podcast_show_speed'],
        'podcast subscriptions, PodcastSubscriptionTest' => ['podcast_subscription_create', 'podcast_subscription_end'],
        'podcast lists, PodcastListTest' => ['podcast_list_bring', 'podcast_list_end'],
        'files of podcast episodes, AwaitedEpisodeTest' => ['podcast_episode_file_request'],
        'reading positions, ReadingPositionTest' => ['reading_issue_position', 'reading_issue_read'],
        'marks of a whole title, PublicationMarkTest' => [
            'reading_publication_read', 'reading_publication_read_undo', 'member_publication_love_set', 'member_publication_love_remove',
        ],
        'marks on pages, PageMarkTest' => [
            'reading_issue_bookmark_set', 'reading_issue_bookmark_remove', 'reading_issue_highlight_add', 'reading_mark_change', 'reading_mark_remove',
        ],
        'video provider order, LibraryProviderOrderTest' => ['admin_video_matches_provider_order_update'],
        'video match administration, VideoMatchControllerTest' => [
            'admin_video_matches_apply', 'admin_video_matches_library_rematch',
            'admin_video_matches_ordering', 'admin_video_matches_assignment',
        ],
        'user and library-access administration' => [
            'admin_user_libraries_grant', 'admin_user_libraries_revoke',
            'admin_users_create', 'admin_users_update', 'admin_users_delete', 'admin_users_disable', 'admin_users_enable',
            'admin_users_assign_roles', 'admin_users_reset_password', 'admin_users_reset_totp', 'admin_users_verify_email',
            'admin_user_settings_set', 'admin_user_settings_reset',
            'admin_login_blocks_delete', 'admin_login_blocks_delete_all',
            'admin_oauth_clients_create', 'admin_oauth_clients_replace_keys', 'admin_oauth_clients_revoke', 'admin_oauth_clients_rotate_secret',
        ],
        'guest accounts, GuestAccountTest' => ['admin_users_create_guest', 'admin_users_setup_link', 'admin_users_extend_guest'],
        'app keys, a member\'s own, AppKeyControllerTest' => ['app_key_create', 'app_key_revoke'],
        'party administration, AdminPartyTest' => ['admin_parties_end', 'admin_parties_remove_member'],
        'party room administration, PartyRoomTest' => ['admin_party_rooms_delete'],
        'guest setup links, GuestSetupLinkTest and GuestSetupRedemptionTest' => [
            'auth_guest_setup_inspect', 'auth_guest_setup_passkey_options', 'auth_guest_setup_passkey', 'auth_guest_setup_password',
        ],
        'WebSocket ticket issuance, OAuthFirewallAcceptanceTest' => ['auth_websocket_ticket'],
        'authentication and OAuth' => [
            'auth_login_login', 'auth_logout', 'auth_refresh', 'auth_register', 'auth_email_verify',
            'auth_me_update', 'auth_me_email', 'auth_me_email_verification', 'auth_me_password',
            'auth_password_reset', 'auth_password_reset_request', 'auth_passkey_login_passkey',
            'passkey_options', 'passkey_register', 'passkey_authenticate', 'passkey_authenticate_options', 'passkey_delete',
            'passkey_step_up_options',
            'totp_setup', 'totp_enable', 'totp_disable',
            'oauth_token', 'oauth_par', 'oauth_revoke', 'oauth_authorize_decision', 'oauth_clients_create', 'oauth_clients_revoke',
            'oauth_device_authorize', 'oauth_device_approve', 'signed_in_device_revoke',
        ],
        'playback sessions and devices' => [
            'playback_endpoint', 'playback_transfer', 'playback_ack', 'playback_observe', 'playback_control', 'playback_advance',
            'playback_reconcile', 'playback_recover_local', 'playback_close', 'playback_override', 'device_register', 'device_rename', 'device_forget',
        ],
        'companions' => [
            'companion_pairing_code_create', 'companion_register', 'companion_channel_ticket', 'companion_revoke',
            'companion_receiver_grant_create', 'companion_receiver_grant_renew', 'companion_receiver_grant_revoke',
            'receiver_grant_create', 'receiver_grant_renew', 'receiver_grant_revoke', 'receiver_grant_renew_token',
        ],
        'radio' => [
            'radio_session_start', 'radio_session_stop', 'radio_source_create',
            'radio_starred_star', 'radio_starred_unstar',
            'radio_subscription_subscribe', 'radio_subscription_unsubscribe', 'radio_subscription_refresh',
        ],
        'discovery' => ['discovery_register', 'discovery_pairing_code', 'discovery_qr_payload', 'discovery_complete_pairing'],
        'party' => [
            'party_session_create', 'party_session_join', 'party_session_leave', 'party_session_end',
            'party_playback_command', 'party_playback_step_out', 'party_playback_return', 'party_playback_report',
            'party_member_update_me', 'party_member_transfer_host', 'party_member_remove',
            'party_invitation_invite', 'party_invitation_revoke', 'party_session_decline_invitation',
            'party_join_request_ask', 'party_join_request_cancel', 'party_join_request_admit', 'party_join_request_decline',
            'party_queue_add', 'party_queue_move', 'party_queue_remove',
            'party_recap_playlist',
            'party_room_create', 'party_room_rename', 'party_room_delete', 'party_room_member_remove',
        ],
        'member movie collections, PersonalMovieCollectionControllerTest' => [
            'movie_collection_create', 'movie_collection_rename', 'movie_collection_delete',
            'movie_collection_add_movie', 'movie_collection_remove_movie', 'movie_collection_reorder',
        ],
        'member love, MemberLoveControllerTestCase' => [
            'member_song_love_set', 'member_song_love_remove', 'member_album_love_set', 'member_album_love_remove',
            'member_artist_love_set', 'member_artist_love_remove', 'member_movie_love_set', 'member_movie_love_remove',
        ],
        'movie artwork, MovieArtworkCommandsTest' => ['movie_artwork_set', 'movie_artwork_remove'],
        'activity' => ['activity_play'],
        'download choices, a POST that writes nothing, DownloadChoicesTest' => ['download_choices'],
        'offline downloads, DownloadRequestTest and DownloadEstimateTest' => [
            'download_create', 'download_delete', 'download_retry', 'download_estimate_create',
        ],
        'offline download administration, AdminDownloadTest' => ['admin_downloads_discard'],
        'fetch confirmation of the member\'s own download, DownloadTransferTest' => ['download_fetched'],
        'download presets of the member\'s own devices, DownloadPresetTest' => [
            'download_preset_create', 'download_preset_update', 'download_preset_delete',
        ],
        'member viewing state, WatchedControllerTest' => ['activity_video_progress', 'activity_video_credits', 'activity_watched_update'],
        'notifications, push subscriptions and webhooks' => [
            'notification_mark_read', 'notification_mark_all_read', 'notification_delete', 'notification_preference_update',
            'push_subscribe', 'push_unsubscribe', 'push_remove_all',
            'webhook_create', 'webhook_update', 'webhook_delete', 'webhook_rotate_secret',
        ],
        'recommendations' => [
            'recommendation_store', 'recommendation_destroy', 'recommendation_destroy_by_source',
            'admin_recommendations_generate', 'admin_recommendations_job_cancel', 'admin_recommendations_job_requeue',
        ],
        'QoL administration' => ['admin_qol_profile', 'admin_qol_reset'],
        'media and metadata administration' => ['admin_media_prune_missing', 'admin_metadata_trigger_sync', 'metadata_extract', 'metadata_match'],
        'stream signing, SignedDeliveryFirewallTest' => ['stream_signing_sign'],
        'subtitle asset grants, SubtitleAssetControllerTest' => ['subtitle_asset_sign'],
        'media delivery negotiation' => ['stream_delivery'],
        'transcode sessions and jobs' => [
            'transcode_session_create', 'transcode_session_update', 'transcode_session_cancel',
            'transcode_session_pause', 'transcode_session_resume', 'transcode_session_position',
            'transcode_job_cleanup',
        ],
        'disc menu sessions, DiscMenuControllerTest' => ['disc_menu_create', 'disc_menu_input', 'disc_menu_close'],
        'output assignments, EqOutputAssignmentControllerTest' => [
            'eq_output_assignments_create', 'eq_output_assignments_update', 'eq_output_assignments_delete',
        ],
        'user preferences' => [
            'accent_color_update', 'audio_preferences_update', 'audio_preferences_rollback',
            'eq_profiles_create', 'eq_profiles_update', 'eq_profiles_delete', 'eq_profiles_activate',
            'layout_preferences_update', 'layout_preferences_rollback',
            'player_preferences_update', 'player_preferences_rollback',
            'sidebar_config_update', 'sidebar_config_delete', 'theme_mood_update',
            'user_settings_set', 'user_settings_reset', 'subtitle_preferences_save', 'subtitle_preferences_reset',
            'audio_track_preferences_save', 'audio_track_preferences_reset',
        ],
        'operator monitoring, settings and scheduling' => [
            // The admin log viewer's query takes its filters as a POST body; it changes nothing.
            'admin_logs_query',
            'monitor_jobs_cancel', 'monitor_jobs_retry', 'monitor_prune',
            'monitor_ratelimiters_clear', 'monitor_ratelimiters_clear_all',
            'monitor_transport_failed_retry', 'monitor_transport_failed_remove', 'monitor_transport_failed_flush',
            'admin_settings_update', 'admin_settings_reset',
            'admin_scheduler_create', 'admin_scheduler_update', 'admin_scheduler_delete',
            'admin_scheduler_enable', 'admin_scheduler_disable', 'admin_scheduler_pause', 'admin_scheduler_resume', 'admin_scheduler_trigger',
            'debug_spans_clear',
        ],
    ];

    private static RouteCollection $routes;

    public static function setUpBeforeClass(): void
    {
        $locator = new FileLocator([self::projectDir() . '/config']);
        $classLoader = new AttributeRouteControllerLoader('prod');
        $loader = new DelegatingLoader(new LoaderResolver([
            new YamlFileLoader($locator, 'prod'),
            $classLoader,
            new AttributeDirectoryLoader($locator, $classLoader),
            new AttributeFileLoader($locator, $classLoader),
            new Psr4DirectoryLoader($locator),
        ]));
        $routes = $loader->load('routes.yaml');
        self::assertInstanceOf(RouteCollection::class, $routes);
        self::$routes = $routes;
    }

    public function testEveryMutationRouteIsExcludedByNameOrHasMatrixRows(): void
    {
        $mutations = self::mutationRoutes(self::$routes);
        $excluded = array_merge(...array_values(self::EXCLUDED));
        $covered = self::coveredRoutes();

        $unknownExclusions = array_diff($excluded, array_keys($mutations));
        self::assertSame([], array_values($unknownExclusions), 'An exclusion names a route the router no longer has.');
        $excludedAndCovered = array_intersect($excluded, $covered);
        self::assertSame([], array_values($excludedAndCovered), 'A route is both excluded and covered by a matrix.');
        $uniqueExclusions = array_unique($excluded);
        self::assertSame($excluded, array_values($uniqueExclusions), 'A route is excluded twice.');
        foreach ($covered as $name) {
            self::assertNotNull(self::$routes->get($name), 'The matrix key "' . $name . '" is not a route.');
        }

        $remainder = array_diff(array_keys($mutations), $excluded) |> array_values(...);
        $coveredMutations = array_intersect($covered, array_keys($mutations));
        self::assertEqualsCanonicalizing(
            array_values($coveredMutations),
            $remainder,
            'A mutation route is neither excluded here nor covered by the catalog or playlist matrix.',
        );
    }

    public function testANewMutationRouteFailsThePlacementUntilItIsExcludedOrCovered(): void
    {
        $routes = clone self::$routes;
        $routes->add('album_relabel', new Route('/api/albums/{publicId}/relabel', methods: ['POST']));
        $excluded = array_merge(...array_values(self::EXCLUDED));

        $unplaced = array_values(array_diff(array_keys(self::mutationRoutes($routes)), $excluded, self::coveredRoutes()));

        self::assertSame(['album_relabel'], $unplaced);
    }

    /**
     * The catalog matrix keys and the playlist matrix keys. The playlist suite is required by
     * name: a missing class or constant is a failure, not an empty set.
     *
     * @return list<string>
     */
    private static function coveredRoutes(): array
    {
        $suites = array_filter([self::PLAYLIST_SUITE], class_exists(...));
        self::assertNotSame([], $suites, 'The playlist mutation suite ' . self::PLAYLIST_SUITE . ' is missing; its route keys are part of this inventory.');
        $constants = array_filter([self::PLAYLIST_SUITE . '::ROUTE_KEYS'], defined(...));
        self::assertNotSame([], $constants, 'The playlist mutation suite must expose its route keys as the public constant ROUTE_KEYS.');
        $covered = [...CatalogMutationFirewallTest::ROUTE_KEYS, ...PlaylistMutationFirewallTest::ROUTE_KEYS];
        $uniqueCovered = array_unique($covered);
        self::assertSame($covered, array_values($uniqueCovered), 'A route key is listed twice across the matrices.');

        return $covered;
    }

    /**
     * Routes under the API prefix that accept a method other than GET or HEAD, by name.
     *
     * @return array<string, Route>
     */
    private static function mutationRoutes(RouteCollection $routes): array
    {
        $mutations = [];
        foreach ($routes as $name => $route) {
            if (!str_starts_with($route->getPath(), self::API_PREFIX)) {
                continue;
            }
            if ($route->getMethods() !== [] && array_diff($route->getMethods(), ['GET', 'HEAD']) === []) {
                continue;
            }
            $mutations[$name] = $route;
        }

        return $mutations;
    }

    private static function projectDir(): string
    {
        return dirname(__DIR__, 5);
    }
}
