<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

/**
 * Which routes a delegated access token may reach.
 *
 * A token issued to a client other than Baander's own is delegated: it reaches a public
 * route, a route every token reaches, or a route one of its scopes covers, and nothing else.
 * Every route is named in exactly one list. A route that requires an admin role is first-party only, whatever area
 * it belongs to. A test holds the lists to the compiled routes, so a new route stays out of
 * reach of delegated tokens until it is classified here.
 */
final class ScopeRouteMap
{
    public const string PROFILE = 'profile';
    public const string EMAIL = 'email';
    public const string LIBRARY = 'library';
    public const string PLAYLIST = 'playlist';
    public const string PREFERENCES = 'preferences';
    public const string LIVE = 'live';

    /**
     * Routes that need no access token: sign-in, registration and recovery, the OAuth
     * endpoints clients call with their own authentication, discovery documents, probes,
     * the web app shell, and media URLs whose signature stands in for the token.
     *
     * @var list<string>
     */
    public const array PUBLIC_ROUTES = [
        'subsonic_rest',
        'oauth_authorization_server_metadata', 'jwks', 'oauth_par', 'oauth_token', 'oauth_device_authorize',
        'passkey_authenticate_options', 'passkey_authenticate', 'auth_passkey_login_passkey', 'auth_register',
        'auth_refresh', 'auth_password_reset_request', 'auth_password_reset',
        'auth_guest_setup_inspect', 'auth_guest_setup_passkey_options', 'auth_guest_setup_passkey',
        'auth_guest_setup_password', 'auth_login_login', 'auth_registration', 'health_check', 'health_ready',
        'health_live', 'prometheus_metrics', 'stream_artifact_master', 'stream_artifact_media',
        'stream_artifact_init', 'stream_artifact_segment', 'stream_master_manifest', 'stream_media_manifest',
        'stream_dash_manifest', 'stream_subtitle_manifest', 'stream_segment_init_segment',
        'stream_segment_segment', 'stream_segment_subtitle_segment', 'subtitle_asset_file',
        'receiver_track', 'receiver_spoken', 'receiver_video', 'receiver_master_manifest', 'receiver_media_manifest',
        'receiver_init_segment', 'receiver_segment', 'receiver_subtitle_manifest', 'receiver_subtitle_segment',
        'receiver_grant_renew_token',
        'companion_register', 'companion_channel_ticket', 'companion_receiver_grant_create',
        'companion_receiver_grant_renew', 'companion_receiver_grant_revoke',
        'download_transfer', 'cast_receiver_entry', 'cast_receiver_directory', 'spa_index', 'spa_catchall',
    ];

    /**
     * Routes every authenticated token reaches, whatever its scopes: revoking its own token
     * chain, which RevokeTokenHandler limits to the caller's tokens.
     *
     * @var list<string>
     */
    public const array EVERY_TOKEN_ROUTES = ['oauth_revoke'];

    /**
     * Routes only Baander's own web and desktop apps reach.
     *
     * @var list<string>
     */
    public const array FIRST_PARTY_ROUTES = [
        // Administration, monitoring and diagnostics; each requires an admin role.
        'admin_activity_summary', 'admin_activity_top_tracks', 'admin_activity_top_artists',
        'admin_activity_engagement', 'admin_actions_list', 'admin_login_blocks_list', 'admin_login_blocks_delete',
        'admin_login_blocks_delete_all', 'admin_oauth_clients_list', 'admin_oauth_clients_create',
        'admin_oauth_clients_rotate_secret', 'admin_oauth_clients_replace_keys', 'admin_oauth_clients_revoke',
        'admin_logs_sources', 'admin_logs_entries', 'admin_logs_detail', 'admin_logs_query',
        'admin_users_list', 'admin_users_create', 'admin_users_update', 'admin_users_delete',
        'admin_users_assign_roles', 'admin_users_reset_password', 'admin_users_reset_totp', 'admin_users_verify_email', 'admin_users_disable', 'admin_users_enable',
        'admin_users_create_guest', 'admin_users_setup_link', 'admin_users_extend_guest',
        'admin_parties_list', 'admin_parties_show', 'admin_parties_end', 'admin_parties_remove_member',
        'admin_party_rooms_list', 'admin_party_rooms_delete',
        'admin_user_settings_index', 'admin_user_settings_set', 'admin_user_settings_reset',
        'admin_album_delete_preview', 'admin_album_delete', 'admin_song_delete_preview', 'admin_song_delete',
        'admin_albums_duplicates', 'admin_metadata_match_reviews', 'admin_metadata_match_candidates',
        'admin_metadata_match_comparison', 'admin_metadata_match_apply', 'admin_user_libraries_index',
        'admin_user_libraries_grant', 'admin_user_libraries_revoke', 'admin_lyrics_coverage',
        'admin_lyrics_bulk_fetch', 'admin_lyrics_sync_status', 'admin_media_storage_stats',
        'admin_media_prune_missing', 'admin_media_missing_check', 'admin_downloads_list', 'admin_downloads_discard', 'admin_metadata_sync_status',
        'admin_metadata_trigger_sync', 'admin_metadata_providers', 'admin_metadata_provider_update',
        'admin_video_matches_provider_order', 'admin_video_matches_provider_order_update',
        'admin_video_matches_reviews', 'admin_video_matches_candidates', 'admin_video_matches_apply',
        'admin_video_matches_library_rematch_preview', 'admin_video_matches_library_rematch',
        'admin_video_matches_ordering', 'admin_video_matches_assignment',
        'admin_intro_settings', 'admin_intro_update', 'admin_intro_inspect', 'admin_intro_analyze', 'admin_intro_correct',
        'admin_reading_publication_rename', 'admin_reading_issue_correct', 'admin_reading_issue_join',
        'admin_reading_issue_separate', 'admin_reading_review',
        'admin_audiobook_show', 'admin_audiobook_correct', 'admin_audiobook_join', 'admin_audiobook_split',
        'admin_audiobook_cover_set', 'admin_audiobook_review',
        'admin_book_show', 'admin_book_correct', 'admin_book_join', 'admin_book_separate', 'admin_book_review',
        'admin_podcast_show_show', 'admin_podcast_show_correct', 'admin_podcast_show_cover_set', 'admin_podcast_show_episodes',
        'admin_podcast_episode_show', 'admin_podcast_episode_correct', 'admin_podcast_review',
        // Addresses that can hold the key of a subscriber.
        'podcast_subscription_index', 'podcast_subscription_create', 'podcast_subscription_end',
        'podcast_list_save', 'podcast_list_bring', 'podcast_list_end',
        'admin_qol_status', 'admin_qol_streams',
        'admin_qol_profile', 'admin_qol_reset', 'admin_recommendations_coverage',
        'admin_recommendations_source_quality', 'admin_recommendations_freshness',
        'admin_recommendations_generate', 'admin_recommendations_job_status',
        'admin_recommendations_job_requeue', 'admin_recommendations_job_cancel',
        'admin_recommendations_jobs_list', 'admin_scheduler_list', 'admin_scheduler_show',
        'admin_scheduler_create', 'admin_scheduler_update', 'admin_scheduler_delete', 'admin_scheduler_pause',
        'admin_scheduler_resume', 'admin_scheduler_trigger', 'admin_scheduler_enable',
        'admin_scheduler_disable', 'admin_scheduler_commands', 'debug_config_check', 'debug_coroutines',
        'monitor_analytics_summary', 'monitor_analytics_timing', 'monitor_analytics_failures',
        'monitor_status', 'monitor_jobs', 'monitor_jobs_detail', 'monitor_prune', 'monitor_jobs_retry',
        'monitor_jobs_cancel', 'monitor_ratelimiters_list', 'monitor_ratelimiters_clear_all',
        'monitor_ratelimiters_clear', 'debug_stats', 'debug_spans', 'debug_spans_clear',
        'admin_settings_index', 'admin_settings_definitions', 'admin_settings_update', 'admin_settings_reset',
        'monitor_transport_status', 'monitor_transport_failed_list', 'monitor_transport_failed_show',
        'monitor_transport_failed_flush', 'monitor_transport_failed_retry', 'monitor_transport_failed_remove',
        'debug_workers', 'debug_health',
        // Catalog, library, lyrics, metadata, radio source, transcode job, webhook and server
        // registration administration; each requires an admin role.
        'album_update', 'album_merge', 'album_destroy', 'album_cover_upload', 'album_cover_delete',
        'artist_store', 'artist_update', 'artist_destroy', 'artist_add_song', 'artist_remove_song',
        'artist_update_song_role', 'artist_add_album', 'artist_remove_album', 'artist_update_album_role',
        'artist_cover_upload', 'artist_cover_delete',
        'album_covers_extract', 'genre_store', 'genre_update',
        'genre_destroy', 'genre_add_song', 'genre_remove_song', 'genre_add_album', 'genre_remove_album',
        'movie_update', 'movie_destroy', 'movie_artwork_set', 'movie_artwork_remove', 'song_update', 'song_destroy', 'discovery_register', 'library_store',
        'library_update', 'library_delete', 'library_scan', 'library_validate_path', 'library_scan_all',
        'lyrics_song_lyrics_fetch', 'lyrics_search', 'lyrics_apply', 'metadata_extract', 'metadata_match',
        'webhook_index', 'webhook_create', 'webhook_update', 'webhook_delete', 'webhook_rotate_secret',
        'radio_source_create', 'transcode_job_cleanup',
        // Account security, sign-in sessions and live connections.
        'live_recovery', 'passkey_list', 'passkey_options', 'passkey_register', 'passkey_delete', 'passkey_step_up_options',
        'totp_setup', 'totp_enable', 'totp_disable', 'auth_logout', 'auth_me_update',
        'auth_me_email_verification', 'auth_me_email', 'auth_me_password', 'auth_email_verify',
        // Consent, device approval and client management.
        'oauth_clients_index', 'oauth_clients_create', 'oauth_clients_revoke', 'oauth_authorize',
        'oauth_authorize_decision', 'oauth_device_verify', 'oauth_device_approve',
        'signed_in_device_list', 'signed_in_device_revoke', 'app_key_list', 'app_key_create', 'app_key_revoke',
        // MusicBrainz lookups for metadata matching, and server pairing.
        'discovery_pairing_code', 'discovery_qr_payload', 'discovery_complete_pairing',
        'metadata_browse_artist', 'metadata_browse_release_group', 'metadata_search_artist',
        'metadata_search_album', 'metadata_search_song',
        // Notifications, push subscriptions and listening parties.
        'notification_index', 'notification_unread_count', 'notification_mark_read',
        'notification_mark_all_read', 'notification_delete', 'notification_preference_index',
        'notification_preference_update', 'push_key', 'push_subscribe', 'push_unsubscribe', 'push_remove_all',
        'party_invitation_index', 'party_invitation_invite', 'party_invitation_revoke', 'party_member_index',
        'party_member_update_me', 'party_member_transfer_host', 'party_session_create', 'party_session_index',
        'party_session_show', 'party_session_join', 'party_session_leave', 'party_session_end',
        'party_playback_command', 'party_playback_step_out', 'party_playback_return', 'party_playback_report',
        'party_playback_time', 'party_queue_add', 'party_queue_move', 'party_queue_remove',
        'party_session_preview', 'party_session_invitations', 'party_session_decline_invitation',
        'party_member_remove', 'party_join_request_ask', 'party_join_request_cancel', 'party_join_request_index', 'party_join_request_admit',
        'party_join_request_decline', 'party_people_search', 'party_item_show', 'party_item_artwork',
        'party_recap_show', 'party_recap_playlist', 'party_room_index', 'party_room_create', 'party_room_rename',
        'party_room_delete', 'party_room_preview', 'party_room_member_index', 'party_room_member_remove',
        'party_room_recaps',
        // Private movie collections and search that includes their names.
        'movie_collection_index', 'movie_collection_show', 'movie_collection_create',
        'movie_collection_rename', 'movie_collection_delete', 'movie_collection_add_movie',
        'movie_collection_remove_movie', 'movie_collection_reorder', 'movie_search',
        // The web app's appearance and layout.
        'accent_color_index', 'accent_color_update',
        'layout_preferences_index', 'layout_preferences_update', 'layout_preferences_history',
        'layout_preferences_rollback', 'sidebar_config_get',
        'sidebar_config_update', 'sidebar_config_delete', 'theme_mood_index', 'theme_mood_update',
        // Companion pairing and management.
        'companion_pairing_code_create', 'companion_index', 'companion_revoke',
    ];

    /**
     * Routes a delegated token reaches when it holds any of the listed scopes.
     *
     * @var array<string, list<string>>
     */
    public const array SCOPED_ROUTES = [
        // Reading the user's own profile.
        'auth_me' => [self::PROFILE, self::EMAIL],
        // Browsing, streaming, playback and its coordination, transcoding, devices, loves,
        // listening history, recommendations and radio.
        'transcode_job_list' => [self::LIBRARY],
        'transcode_session_list' => [self::LIBRARY],
        'activity_history' => [self::LIBRARY],
        'activity_play' => [self::LIBRARY],
        'activity_video_progress' => [self::LIBRARY],
        'activity_video_credits' => [self::LIBRARY],
        'activity_watched_update' => [self::LIBRARY],
        'member_movie_love_index' => [self::LIBRARY],
        'member_movie_love_state' => [self::LIBRARY],
        'member_movie_love_set' => [self::LIBRARY],
        'member_movie_love_remove' => [self::LIBRARY],
        'member_song_love_index' => [self::LIBRARY],
        'member_song_love_state' => [self::LIBRARY],
        'member_song_love_set' => [self::LIBRARY],
        'member_song_love_remove' => [self::LIBRARY],
        'member_album_love_index' => [self::LIBRARY],
        'member_album_love_state' => [self::LIBRARY],
        'member_album_love_set' => [self::LIBRARY],
        'member_album_love_remove' => [self::LIBRARY],
        'member_artist_love_index' => [self::LIBRARY],
        'member_artist_love_state' => [self::LIBRARY],
        'member_artist_love_set' => [self::LIBRARY],
        'member_artist_love_remove' => [self::LIBRARY],
        'member_movie_recent' => [self::LIBRARY],
        'user_recent' => [self::LIBRARY],
        'user_albums_not_played' => [self::LIBRARY],
        'member_continue_watching' => [self::LIBRARY],
        'member_up_next' => [self::LIBRARY],
        'member_continue_reading' => [self::LIBRARY],
        'member_continue_listening' => [self::LIBRARY],
        'audiobook_index' => [self::LIBRARY],
        'audiobook_author_index' => [self::LIBRARY],
        'audiobook_series_index' => [self::LIBRARY],
        'audiobook_show' => [self::LIBRARY],
        'audiobook_position' => [self::LIBRARY],
        'audiobook_finished' => [self::LIBRARY],
        'audiobook_speed' => [self::LIBRARY],
        'member_continue_listening_episodes' => [self::LIBRARY],
        'podcast_show_index' => [self::LIBRARY],
        'podcast_show_show' => [self::LIBRARY],
        'podcast_show_episodes' => [self::LIBRARY],
        'podcast_show_messages' => [self::LIBRARY],
        'podcast_show_order' => [self::LIBRARY],
        'podcast_show_speed' => [self::LIBRARY],
        'podcast_episode_index' => [self::LIBRARY],
        'podcast_episode_show' => [self::LIBRARY],
        'podcast_episode_position' => [self::LIBRARY],
        'podcast_episode_finished' => [self::LIBRARY],
        'podcast_episode_file_show' => [self::LIBRARY],
        'podcast_episode_file_request' => [self::LIBRARY],
        'book_index' => [self::LIBRARY],
        'book_author_index' => [self::LIBRARY],
        'book_series_index' => [self::LIBRARY],
        'book_show' => [self::LIBRARY],
        'book_position' => [self::LIBRARY],
        'book_read' => [self::LIBRARY],
        'book_files' => [self::LIBRARY],
        'book_prepared_file' => [self::LIBRARY],
        'book_original_file' => [self::LIBRARY],
        'book_marks' => [self::LIBRARY],
        'book_bookmark_set' => [self::LIBRARY],
        'book_highlight_add' => [self::LIBRARY],
        'book_mark_change' => [self::LIBRARY],
        'book_mark_remove' => [self::LIBRARY],
        'book_search' => [self::LIBRARY],
        'book_text_search' => [self::LIBRARY],
        'member_continue_reading_books' => [self::LIBRARY],
        'member_book_marks' => [self::LIBRARY],
        'member_book_love_set' => [self::LIBRARY],
        'member_book_love_remove' => [self::LIBRARY],
        'reading_publication_index' => [self::LIBRARY],
        'reading_publication_show' => [self::LIBRARY],
        'reading_publication_issues' => [self::LIBRARY],
        'reading_publication_read' => [self::LIBRARY],
        'reading_publication_read_undo' => [self::LIBRARY],
        'member_publication_love_set' => [self::LIBRARY],
        'member_publication_love_remove' => [self::LIBRARY],
        'reading_issue_index' => [self::LIBRARY],
        'reading_issue_show' => [self::LIBRARY],
        'reading_issue_position' => [self::LIBRARY],
        'reading_issue_read' => [self::LIBRARY],
        'reading_issue_marks' => [self::LIBRARY],
        'reading_issue_bookmark_set' => [self::LIBRARY],
        'reading_issue_bookmark_remove' => [self::LIBRARY],
        'reading_issue_highlight_add' => [self::LIBRARY],
        'reading_mark_change' => [self::LIBRARY],
        'reading_mark_remove' => [self::LIBRARY],
        'member_reading_marks' => [self::LIBRARY],
        'reading_issue_page' => [self::LIBRARY],
        'reading_issue_page_text' => [self::LIBRARY],
        'reading_issue_page_words' => [self::LIBRARY],
        'reading_issue_file' => [self::LIBRARY],
        'reading_issue_search' => [self::LIBRARY],
        'reading_search' => [self::LIBRARY],
        'album_index' => [self::LIBRARY],
        'album_show' => [self::LIBRARY],
        'album_cover' => [self::LIBRARY],
        'album_duplicates' => [self::LIBRARY],
        'artist_index' => [self::LIBRARY],
        'artist_show' => [self::LIBRARY],
        'genre_index' => [self::LIBRARY],
        'genre_show' => [self::LIBRARY],
        'movie_index' => [self::LIBRARY],
        'movie_show' => [self::LIBRARY],
        'movie_discovery_home' => [self::LIBRARY],
        'movie_discovery_genres' => [self::LIBRARY],
        'movie_discovery_franchises' => [self::LIBRARY],
        'movie_discovery_franchise' => [self::LIBRARY],
        'movie_search_people' => [self::LIBRARY],
        'movie_director_index' => [self::LIBRARY],
        'movie_director_show' => [self::LIBRARY],
        'movie_director_movies' => [self::LIBRARY],
        'video_playback_information' => [self::LIBRARY],
        'video_playback_preview' => [self::LIBRARY],
        'person_index' => [self::LIBRARY],
        'person_show' => [self::LIBRARY],
        'person_credits' => [self::LIBRARY],
        'person_movie_credits' => [self::LIBRARY],
        'person_artist' => [self::LIBRARY],
        'tv_series_index' => [self::LIBRARY],
        'tv_series_show' => [self::LIBRARY],
        'tv_series_episodes' => [self::LIBRARY],
        'tv_episode_show' => [self::LIBRARY],
        'tv_episode_intro_segments' => [self::LIBRARY],
        'episode_up_next' => [self::LIBRARY],
        'tv_series_credits' => [self::LIBRARY],
        'tv_episode_credits' => [self::LIBRARY],
        'song_index' => [self::LIBRARY],
        'song_show' => [self::LIBRARY],
        'library_index' => [self::LIBRARY],
        'library_show' => [self::LIBRARY],
        'library_stats' => [self::LIBRARY],
        'lyrics_song_lyrics' => [self::LIBRARY],
        'stream_delivery' => [self::LIBRARY],
        'download_choices' => [self::LIBRARY],
        'download_estimate_create' => [self::LIBRARY],
        'download_estimate_show' => [self::LIBRARY],
        'download_create' => [self::LIBRARY],
        'download_list' => [self::LIBRARY],
        'download_show' => [self::LIBRARY],
        'download_delete' => [self::LIBRARY],
        'download_retry' => [self::LIBRARY],
        'download_fetched' => [self::LIBRARY],
        'download_preset_list' => [self::LIBRARY],
        'download_preset_create' => [self::LIBRARY],
        'download_preset_update' => [self::LIBRARY],
        'download_preset_delete' => [self::LIBRARY],
        'image_show' => [self::LIBRARY],
        'image_file' => [self::LIBRARY],
        'image_blurhash' => [self::LIBRARY],
        'stream_track' => [self::LIBRARY],
        // A signed URL needs no token; a presented token also needs the library scope.
        'stream_original_video' => [self::LIBRARY],
        'stream_original_track' => [self::LIBRARY],
        'stream_original_spoken' => [self::LIBRARY],
        'spoken_item_show' => [self::LIBRARY],
        'radio_subscription_list' => [self::LIBRARY],
        'radio_subscription_subscribe' => [self::LIBRARY],
        'radio_subscription_unsubscribe' => [self::LIBRARY],
        'radio_subscription_refresh' => [self::LIBRARY],
        'radio_session_get' => [self::LIBRARY],
        'radio_session_start' => [self::LIBRARY],
        'radio_session_stop' => [self::LIBRARY],
        'radio_source_list' => [self::LIBRARY],
        'radio_countries' => [self::LIBRARY],
        'radio_stations' => [self::LIBRARY],
        'radio_starred_list' => [self::LIBRARY],
        'radio_starred_star' => [self::LIBRARY],
        'radio_starred_unstar' => [self::LIBRARY],
        'recommendation_index' => [self::LIBRARY],
        'recommendation_for_you' => [self::LIBRARY],
        'recommendation_by_source' => [self::LIBRARY],
        'recommendation_targeting' => [self::LIBRARY],
        'recommendation_store' => [self::LIBRARY],
        'recommendation_destroy' => [self::LIBRARY],
        'recommendation_destroy_by_source' => [self::LIBRARY],
        'device_register' => [self::LIBRARY],
        'device_list' => [self::LIBRARY],
        'device_rename' => [self::LIBRARY],
        'device_forget' => [self::LIBRARY],
        'playback_endpoint' => [self::LIBRARY],
        'playback_transfer' => [self::LIBRARY],
        'playback_ack' => [self::LIBRARY],
        'playback_observe' => [self::LIBRARY],
        'playback_control' => [self::LIBRARY],
        'playback_advance' => [self::LIBRARY],
        'playback_reconcile' => [self::LIBRARY],
        'playback_recover_local' => [self::LIBRARY],
        'playback_close' => [self::LIBRARY],
        'playback_override' => [self::LIBRARY],
        'playback_snapshot' => [self::LIBRARY],
        'receiver_grant_create' => [self::LIBRARY],
        'receiver_grant_renew' => [self::LIBRARY],
        'receiver_grant_revoke' => [self::LIBRARY],
        'stream_quality_ladder' => [self::LIBRARY],
        'stream_signing_sign' => [self::LIBRARY],
        'subtitle_asset_sign' => [self::LIBRARY],
        'transcode_job_index' => [self::LIBRARY],
        'transcode_job_show' => [self::LIBRARY],
        'transcode_job_metrics' => [self::LIBRARY],
        'transcode_session_create' => [self::LIBRARY],
        'transcode_session_index' => [self::LIBRARY],
        'transcode_session_show' => [self::LIBRARY],
        'transcode_session_pause' => [self::LIBRARY],
        'transcode_session_resume' => [self::LIBRARY],
        'transcode_session_cancel' => [self::LIBRARY],
        'transcode_session_update' => [self::LIBRARY],
        'transcode_session_position' => [self::LIBRARY],
        'disc_menu_create' => [self::LIBRARY],
        'disc_menu_show' => [self::LIBRARY],
        'disc_menu_input' => [self::LIBRARY],
        'disc_menu_presentation' => [self::LIBRARY],
        'disc_menu_overlay' => [self::LIBRARY],
        'disc_menu_overlay_action' => [self::LIBRARY],
        'disc_menu_close' => [self::LIBRARY],
        // Playlists.
        'playlist_index' => [self::PLAYLIST],
        'playlist_store' => [self::PLAYLIST],
        'playlist_show' => [self::PLAYLIST],
        'playlist_update' => [self::PLAYLIST],
        'playlist_destroy' => [self::PLAYLIST],
        'playlist_add_song' => [self::PLAYLIST],
        'playlist_remove_song' => [self::PLAYLIST],
        'playlist_add_collaborator' => [self::PLAYLIST],
        'playlist_remove_collaborator' => [self::PLAYLIST],
        'playlist_reorder' => [self::PLAYLIST],
        // Audio, player, equalizer and subtitle preferences, and the user's settings.
        'audio_preferences_index' => [self::PREFERENCES],
        'audio_preferences_update' => [self::PREFERENCES],
        'audio_preferences_history' => [self::PREFERENCES],
        'audio_preferences_rollback' => [self::PREFERENCES],
        'player_preferences_index' => [self::PREFERENCES],
        'player_preferences_update' => [self::PREFERENCES],
        'player_preferences_history' => [self::PREFERENCES],
        'player_preferences_rollback' => [self::PREFERENCES],
        'eq_profiles_index' => [self::PREFERENCES],
        'eq_profiles_create' => [self::PREFERENCES],
        'eq_profiles_show' => [self::PREFERENCES],
        'eq_profiles_update' => [self::PREFERENCES],
        'eq_profiles_delete' => [self::PREFERENCES],
        'eq_profiles_activate' => [self::PREFERENCES],
        'eq_output_assignments_index' => [self::PREFERENCES],
        'eq_output_assignments_create' => [self::PREFERENCES],
        'eq_output_assignments_show' => [self::PREFERENCES],
        'eq_output_assignments_update' => [self::PREFERENCES],
        'eq_output_assignments_delete' => [self::PREFERENCES],
        'subtitle_preferences_read' => [self::PREFERENCES],
        'subtitle_preferences_save' => [self::PREFERENCES],
        'subtitle_preferences_reset' => [self::PREFERENCES],
        'audio_track_preferences_read' => [self::PREFERENCES],
        'audio_track_preferences_save' => [self::PREFERENCES],
        'audio_track_preferences_reset' => [self::PREFERENCES],
        'user_settings_index' => [self::PREFERENCES],
        'user_settings_set' => [self::PREFERENCES],
        'user_settings_reset' => [self::PREFERENCES],
        // The single-use ticket that opens the live WebSocket.
        'auth_websocket_ticket' => [self::LIVE],
    ];

    /**
     * Whether a delegated token holding these scopes may reach the route.
     *
     * @param list<string> $scopes
     */
    public static function allowsDelegated(mixed $route, array $scopes): bool
    {
        if (!is_string($route)) {
            return false;
        }

        return in_array($route, self::PUBLIC_ROUTES, true)
            || in_array($route, self::EVERY_TOKEN_ROUTES, true)
            || array_intersect(self::SCOPED_ROUTES[$route] ?? [], $scopes) !== [];
    }
}
