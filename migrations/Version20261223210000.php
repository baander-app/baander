<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Shared\Infrastructure\Doctrine\InitialSchemaGuard;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates the whole application schema in an empty database. Table names stay unqualified, so that
 * tests can build the schema in a fixture namespace.
 */
final class Version20261223210000 extends AbstractMigration
{
    /** `start` is the time of day in UTC that the periods count from; a job first runs at the next of those times. */
    public const array SCHEDULED_JOBS = [
        'purge-oauth-codes' => [
            'id' => '0199bf3c-8a00-7000-8000-0a07c0de9e01',
            'name' => 'Purge expired OAuth codes',
            'expression' => '30 3 * * *',
            'command' => 'App\\Auth\\Application\\Command\\OAuth\\PurgeExpiredOAuthCodesCommand',
            'description' => 'Deletes authorization codes and device codes that expired more than an hour ago.',
            'parameters' => [],
            'period' => '24 hours',
            'start' => '3 hours 30 minutes',
        ],
        'generate-recommendations' => [
            'id' => '0199bf3c-8a00-7000-8000-0a07c0de9e02',
            'name' => 'Generate recommendations',
            'expression' => '0 4 * * *',
            'command' => 'App\\Recommendation\\Application\\Command\\GenerateRecommendationsCommand',
            'description' => 'Regenerates recommendation snapshots while the recommendations.auto_generate setting is on.',
            'parameters' => ['mode' => 'incremental', 'automatic' => true],
            'period' => '24 hours',
            'start' => '4 hours',
        ],
        'recover-album-match-queue' => [
            'id' => '0199bf3c-8a00-7000-8000-0a07c0de9e04',
            'name' => 'Recover the album match queue',
            'expression' => '*/10 * * * *',
            'command' => 'App\\Catalog\\Application\\Command\\RecoverAlbumMatchQueueCommand',
            'description' => 'Starts the MusicBrainz album match queue again when a match is due and no queue run is in flight.',
            'parameters' => [],
            'period' => '10 minutes',
            'start' => '0',
        ],
        'purge-revoked-personal-access-clients' => [
            'id' => '0199bf3c-8a00-7000-8000-0a07c0de9e06',
            'name' => 'Purge revoked personal access clients',
            'expression' => '45 3 * * *',
            'command' => 'App\\Auth\\Application\\Command\\OAuth\\PurgeRevokedPersonalAccessClientsCommand',
            'description' => 'Deletes revoked personal access clients and the tokens issued to them.',
            'parameters' => [],
            'period' => '24 hours',
            'start' => '3 hours 45 minutes',
        ],
        'recover-video-match-queue' => [
            'id' => '01a2221e-ed3d-7870-a5e4-1944229e886f',
            'name' => 'Recover the video match queue',
            'expression' => '* * * * *',
            'command' => 'App\\Catalog\\Application\\Command\\RecoverVideoMatchQueueCommand',
            'description' => 'Restarts due video matching and requeues titles whose providers became usable.',
            'parameters' => [],
            'period' => '1 minute',
            'start' => '0',
        ],
        'recover-intro-analysis' => [
            'id' => '01a2221e-ed3d-7870-a5e4-1944229e8870',
            'name' => 'Recover intro analysis',
            'expression' => '* * * * *',
            'command' => 'App\\Catalog\\Application\\Command\\RecoverIntroAnalysisCommand',
            'description' => 'Resume due season intro analysis after lost wake-ups or worker restarts.',
            'parameters' => [],
            'period' => '1 minute',
            'start' => '0',
        ],
        'refresh-video-matches' => [
            'id' => '01a22224-553b-7708-87b8-d410a61bab19',
            'name' => 'Refresh matched video titles',
            'expression' => '15 4 * * *',
            'command' => 'App\\Catalog\\Application\\Command\\RefreshVideoMatchesCommand',
            'description' => 'Refreshes matched movies and TV series from their saved providers and episode orderings.',
            'parameters' => [],
            'period' => '24 hours',
            'start' => '4 hours 15 minutes',
        ],
        'expire-stale-transcode-sessions' => [
            'id' => '01a23741-0a30-7629-9501-05e981d56d95',
            'name' => 'Expire stale transcode sessions',
            'expression' => '* * * * *',
            'command' => 'App\\Transcode\\Application\\Command\\ExpireStaleTranscodeSessionsCommand',
            'description' => 'Ends transcode sessions whose client left, so the worker holding each one stops.',
            'parameters' => [],
            'period' => '1 minute',
            'start' => '0',
        ],
        'clean-up-transcode-jobs' => [
            'id' => '01a23741-0a32-7784-8a82-34c2f58e393f',
            'name' => 'Clean up transcode jobs',
            'expression' => '0 * * * *',
            'command' => 'App\\Transcode\\Application\\Command\\CleanupOrphanedJobsCommand',
            'description' => 'Expires stale transcode sessions, then removes the jobs no session uses, with their output.',
            'parameters' => [],
            'period' => '1 hour',
            'start' => '0',
        ],
        'sweep-transcode-cache' => [
            'id' => '01a23840-8197-7059-95b0-8e961a61be72',
            'name' => 'Sweep the transcode cache',
            'expression' => '30 4 * * *',
            'command' => 'App\\Transcode\\Application\\Command\\SweepTranscodeCacheCommand',
            'description' => 'Deletes idle transcode cache units by age and size budget, and the files of disc menu sessions no worker can run again.',
            'parameters' => [],
            'period' => '24 hours',
            'start' => '4 hours 30 minutes',
        ],
        'disable-expired-guests' => [
            'id' => '01a26b47-f78b-7f57-b360-5b8b5a6a64e9',
            'name' => 'Disable expired guest accounts',
            'expression' => '* * * * *',
            'command' => 'App\\Auth\\Application\\Command\\User\\DisableExpiredGuestAccountsCommand',
            'description' => 'Disables the guest accounts whose expiry has passed, ending their sessions.',
            'parameters' => [],
            'period' => '1 minute',
            'start' => '0',
        ],
        'purge-ended-parties' => [
            'id' => '01a26cc6-149d-7017-9a53-d08aaa81235b',
            'name' => 'Purge ended parties',
            'expression' => '45 4 * * *',
            'command' => 'App\\Party\\Application\\Command\\PurgeEndedPartiesCommand',
            'description' => 'Deletes the parties that ended 30 or more days ago, once their recaps are no longer readable.',
            'parameters' => [],
            'period' => '24 hours',
            'start' => '4 hours 45 minutes',
        ],
        'purge-downloads' => [
            'id' => '01a285ac-0b7d-76db-abde-c9d9c202593f',
            'name' => 'Purge downloads',
            'expression' => '*/15 * * * *',
            'command' => 'App\\Download\\Application\\Command\\PurgeDownloadsCommand',
            'description' => 'Removes the files of downloads past their grace period, of ended downloads and of directories without a download, and releases files left unfetched.',
            'parameters' => [],
            'period' => '15 minutes',
            'start' => '0',
        ],
    ];

    /** Tables whose changed rows publish live updates: the arguments of query_live_capture_row(). */
    private const array ROW_CAPTURES = [
        'album_match_states' => [
            'columns' => 'album_id,state,source,due_at,reason,checked_song_count,checked_at,best_score',
            'families' => 'admin-metadata',
            'routes' => 'admin',
        ],
        'albums' => [
            'columns' => 'id,public_id,library_id,title,type,mbid,discogs_id,spotify_id,year,label,catalog_number,'
                . 'barcode,country,language,disambiguation,annotation,locked_fields,merged_from,cover_image_id,'
                . 'created_at,release_mbid,matched_at',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'library',
        ],
        'artist_album' => [
            'columns' => 'id,artist_id,album_id,role,credited_name',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'album',
        ],
        'artist_song' => [
            'columns' => 'id,artist_id,song_id,role,credited_name',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'song',
        ],
        'artists' => [
            'columns' => 'cover_image_id,id,public_id,name,country,gender,type,life_span_begin,life_span_end,'
                . 'disambiguation,sort_name,biography,mbid,discogs_id,spotify_id,locked_fields,created_at',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'artist',
        ],
        'audio_rendition_runtime' => [
            'columns' => 'rendition_key,track_key,source_signature,source_path,format,bitrate,output_directory,state,'
                . 'generation,partial_path,final_path,error,mode,stream_index,output_container,source_hash,'
                . 'failed_aac_implementation,failure_retryable',
            'families' => 'admin-media',
            'routes' => 'admin',
        ],
        'download_estimates' => [
            'columns' => 'state,reason,progress_percent',
            'families' => 'downloads',
            'routes' => 'user',
        ],
        'failed_messages' => [
            'columns' => 'id,body,headers,queue_name,created_at,available_at,delivered_at',
            'families' => 'admin-jobs',
            'routes' => 'admin',
        ],
        'genre_album' => [
            'columns' => 'id,genre_id,album_id',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'album',
        ],
        'genre_movie' => [
            'columns' => 'id,genre_id,movie_id',
            'families' => 'catalog,libraries,activity,recommendations,admin-media,admin-metadata',
            'routes' => 'movie',
        ],
        'genre_song' => [
            'columns' => 'id,genre_id,song_id,position',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'song',
        ],
        'genres' => [
            'columns' => 'id,public_id,parent_id,name,slug,mbid,created_at',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'genre',
        ],
        'images' => [
            'columns' => 'id,path,extension,mime_type,blurhash,public_id,size,width,height,imageable_type,album_id,'
                . 'artist_id,playlist_id,created_at,library_id',
            'families' => 'catalog,playlists,activity,admin-media',
            'routes' => 'image,library',
        ],
        'job_monitors' => [
            'columns' => 'id,job_uuid,job_id,name,queue,status,queued_at,started_at,finished_at,duration_microseconds,'
                . 'attempt,retried,progress,exception,exception_class,data,data_truncated,audit_log,created_at',
            'families' => 'admin-jobs',
            'routes' => 'admin',
        ],
        'libraries' => [
            'columns' => 'id,public_id,name,slug,path,type,filesystem_type,sort_order,last_scan,created_at,scan_status',
            'families' => 'libraries,catalog,activity,playlists,recommendations,admin-metadata',
            'routes' => 'library-self,admin',
        ],
        'library_disc_backups' => [
            'columns' => 'id,library_id,relative_path,candidate_kind,observed_present,probe_metadata',
            'families' => 'catalog',
            'routes' => 'library',
        ],
        'library_file_index' => [
            'columns' => 'id,library_id,path,hash,size,extension,modified_at,available',
            'families' => 'catalog,libraries,activity,admin-media,playlists,recommendations',
            'routes' => 'library',
        ],
        'library_provider_orders' => [
            'columns' => 'library_id,provider_ids',
            'families' => 'admin-metadata',
            'routes' => 'admin',
        ],
        'login_blocks' => [
            'columns' => 'id,public_id,ip_address,email,field_value,user_agent,created_at',
            'families' => 'admin-security',
            'routes' => 'admin',
        ],
        'lyrics' => [
            'columns' => 'id,song_id,plain_lyrics,synced_lyrics,source,source_url,lrclib_id,is_instrumental,created_at',
            'families' => 'lyrics,admin-metadata',
            'routes' => 'song',
        ],
        'media_activities' => [
            'columns' => 'id,public_id,user_id,activity_type,song_id,album_id,artist_id,movie_id,play_count,'
                . 'last_played_at,last_platform,last_player,created_at',
            'families' => 'activity,recommendations,admin-metadata',
            'routes' => 'user',
        ],
        'movie_collections' => [
            'columns' => 'id,tmdb_collection_id,name,overview,poster_path,backdrop_path',
            'families' => 'catalog,libraries,activity,recommendations,admin-media,admin-metadata',
            'routes' => 'collection',
        ],
        'movie_video' => [
            'columns' => 'id,movie_id,video_id,sort_order',
            'families' => 'catalog,libraries,activity,recommendations,admin-media,admin-metadata',
            'routes' => 'movie',
        ],
        'movies' => [
            'columns' => 'id,public_id,library_id,title,year,summary,tmdb_id,imdb_id,overview,tagline,poster_url,'
                . 'backdrop_url,runtime,rating,original_language,tmdb_collection_id,collection_name,'
                . 'locked_fields,created_at,matched_provider,provider_id,external_ids,hand_matched,release_date',
            'families' => 'catalog,libraries,activity,recommendations,admin-media,admin-metadata',
            'routes' => 'library',
        ],
        'oauth_access_tokens' => [
            'columns' => 'id,chain_id,user_id,client_id,name,scopes,revoked,expires_at,last_refreshed_at,created_at',
            'families' => 'account,devices,admin-security',
            'routes' => 'user,admin',
        ],
        'oauth_clients' => [
            'columns' => 'id,public_id,name,provider,redirect,personal_access_client,password_client,device_client,'
                . 'confidential,first_party,token_endpoint_auth_method,jwks_uri,revoked,user_id,created_at',
            'families' => 'account,admin-users',
            'routes' => 'user,admin',
        ],
        'oauth_refresh_tokens' => [
            'columns' => 'id,chain_id,previous_refresh_token_id,access_token_id,revoked,expires_at,used_at,created_at',
            'families' => 'account,devices,admin-security',
            'routes' => 'refresh-token,admin',
        ],
        'oauth_token_metadata' => [
            'columns' => 'id,token_id,user_agent,device_operating_system,device_name,client_fingerprint,session_id,'
                . 'ip_address,ip_history,ip_change_count,country_code,city,created_at',
            'families' => 'devices,admin-security',
            'routes' => 'token,admin',
        ],
        'offline_downloads' => [
            'columns' => 'state,stage,reason,progress_percent,file_bytes',
            'families' => 'downloads',
            'routes' => 'user',
        ],
        'playlist_collaborators' => [
            'columns' => 'id,playlist_id,user_id,role,created_at',
            'families' => 'playlists,account',
            'routes' => 'playlist,user',
        ],
        'playlist_song' => [
            'columns' => 'id,playlist_id,song_id,position,created_at',
            'families' => 'playlists',
            'routes' => 'playlist',
        ],
        'playlist_statistics' => [
            'columns' => 'id,playlist_id,views,plays,shares,favorites,created_at',
            'families' => 'playlists',
            'routes' => 'playlist',
        ],
        'playlists' => [
            'columns' => 'id,public_id,user_id,name,description,is_public,is_collaborative,is_smart,smart_rules,'
                . 'created_at',
            'families' => 'playlists',
            'routes' => 'playlist-self',
        ],
        'radio_sources' => [
            'columns' => 'id,public_id,name,type,sync_url,sync_schedule,is_active,created_at',
            'families' => 'radio',
            'routes' => 'public,admin',
        ],
        'radio_stations' => [
            'columns' => 'id,public_id,source_id,external_id,name,country,language,genres,tags,streams,logo,website,'
                . 'created_at',
            'families' => 'radio',
            'routes' => 'public,admin',
        ],
        'recommendation_jobs' => [
            'columns' => 'id,public_id,is_full,user_id,status,total_songs,completed_songs,current_strategy,'
                . 'strategy_counts,fail_reason,created_at,started_at,completed_at,metadata,original_job_id',
            'families' => 'recommendations,admin-metadata',
            'routes' => 'recommendation,admin',
        ],
        'recommendations' => [
            'columns' => 'id,public_id,user_id,name,source_type,source_id,target_type,target_id,score,position,'
                . 'created_at',
            'families' => 'recommendations,admin-metadata',
            'routes' => 'recommendation,admin',
        ],
        'scheduled_jobs' => [
            'columns' => 'id,public_id,revision,evaluated_through,recovery_after,name,expression,job_type,command,'
                . 'status,description,parameters,created_at,last_run_at,next_run_at,last_result,run_count,'
                . 'last_failure_at,last_error',
            'families' => 'admin-jobs',
            'routes' => 'admin',
        ],
        'scheduler_occurrence_executions' => [
            'columns' => 'occurrence_id,job_id,attempt_id,deployment_namespace,deployment_boot_id,deployment_epoch,'
                . 'started_at,returned_at',
            'families' => 'admin-jobs',
            'routes' => 'admin',
        ],
        'scheduler_occurrences' => [
            'columns' => 'id,job_id,scheduled_for,origin,job_type,command,dispatch_after,dispatch_token,dispatched_at,'
                . 'created_at,public_id,job_public_id',
            'families' => 'admin-jobs',
            'routes' => 'admin',
        ],
        'songs' => [
            'columns' => 'id,public_id,album_id,title,path,size,mime_type,length,lyrics,track,disc,year,comment,hash,'
                . 'bitrate,sample_rate,channels,codec,explicit,energy,danceability,valence,acousticness,'
                . 'instrumentalness,liveness,spechiness,loudness,mbid,discogs_id,spotify_id,locked_fields,'
                . 'created_at,container_format,stream_index,matched_fields',
            'families' => 'catalog,libraries,activity,playlists,recommendations,admin-metadata',
            'routes' => 'album',
        ],
        'system_settings' => [
            'columns' => 'key,value',
            'families' => 'admin-settings,admin-metadata,recommendations',
            'routes' => 'admin',
        ],
        'transcode_jobs' => [
            'columns' => 'id,public_id,video_id,owner_user_id,quality_tier_name,status,reference_count,total_segments,'
                . 'completed_segments,output_directory,init_segment_path,segment_map,probe_data,video_codec,'
                . 'audio_codec,video_bitrate,audio_bitrate,width,height,framerate,fail_reason,measured_loudness,'
                . 'audio_track_languages,audio_segment_map,created_at,request_id,presentation_key,'
                . 'presentation_selection',
            'families' => 'admin-media',
            'routes' => 'transcode-owner,admin',
        ],
        'transcode_runtime_state' => [
            'columns' => 'job_id,session_id,request_id,desired,desired_revision,observed_revision,generation,outcome,'
                . 'output_directory,error,admission_deadline',
            'families' => 'admin-media',
            'routes' => 'admin',
        ],
        'transcode_sessions' => [
            'columns' => 'id,public_id,user_id,video_id,state,priority,audio_profile,current_segment_index,'
                . 'wall_clock_offset,metrics,created_at,job_id',
            'families' => 'admin-media,sessions',
            'routes' => 'user,admin',
        ],
        'user_library_access' => [
            'columns' => 'user_id,library_id,granted_at',
            'families' => 'account,libraries,catalog,activity,playlists,recommendations,admin-users',
            'routes' => 'user,library,admin',
        ],
        'users' => [
            'columns' => 'id,public_id,name,email,email_verified_at,pending_email,created_at,roles,disabled,guest,'
                . 'guest_expires_at',
            'families' => 'account,admin-users,activity',
            'routes' => 'self,admin',
        ],
        'video_disc_titles' => [
            'columns' => 'video_id,disc_backup_id,title_key,source_revision',
            'families' => 'catalog',
            'routes' => 'disc-backup',
        ],
        'video_match_states' => [
            'columns' => 'id,series_id,movie_id,status,source,due_at,reason,best_score,checked_at',
            'families' => 'admin-metadata',
            'routes' => 'admin',
        ],
        'video_placements' => [
            'columns' => 'id,public_id,library_id,video_id,series_id,movie_id,relative_path,raw_parse,extra_kind,'
                . 'assigned,review_reason,sort_order,created_at,review_checked_at',
            'families' => 'admin-metadata',
            'routes' => 'admin',
        ],
        'video_provider_pauses' => [
            'columns' => 'provider,failure_kind,failure_count,retry_at',
            'families' => 'admin-metadata',
            'routes' => 'admin',
        ],
        'videos' => [
            'columns' => 'id,public_id,path,hash,duration,height,width,video_bitrate,framerate,probe,created_at',
            'families' => 'catalog,libraries,activity,recommendations,admin-media,admin-metadata',
            'routes' => 'video',
        ],
        'webhooks' => [
            'columns' => 'id,public_id,url,category_filter,created_at',
            'families' => 'admin-settings',
            'routes' => 'admin',
        ],
    ];

    /** User-owned tables, captured once per statement: the arguments of query_live_capture_users_statement(). */
    private const array USER_CAPTURES = [
        'album_loves' => [
            'columns' => 'album_id,user_id,loved_at',
            'families' => 'activity',
            'routes' => 'user',
        ],
        'artist_loves' => [
            'columns' => 'artist_id,user_id,loved_at',
            'families' => 'activity',
            'routes' => 'user',
        ],
        'country_subscriptions' => [
            'columns' => 'id,public_id,user_id,source_id,country_code,last_synced_at,created_at',
            'families' => 'radio',
            'routes' => 'user',
        ],
        'devices' => [
            'columns' => 'id,public_id,user_id,device_id,name,created_at',
            'families' => 'devices,sessions',
            'routes' => 'user',
        ],
        'eq_device_profiles' => [
            'columns' => 'id,public_id,user_id,name,icon,device_id,payload,is_default,sort_order,version,created_at',
            'families' => 'preferences',
            'routes' => 'user',
        ],
        'eq_output_assignments' => [
            'columns' => 'id,public_id,user_id,device_public_id,output_key,label,profile_public_id,created_at,'
                . 'updated_at',
            'families' => 'preferences',
            'routes' => 'user',
        ],
        'listening_sessions' => [
            'columns' => 'id,public_id,user_id,active_device_id,queue,current_track_index,playback_state,created_at,'
                . 'revision,media,desired_state,observed_state,selected_destination_id,active_incarnation_id,'
                . 'viewing_generation,previous_viewing_generation,autoplay_cancelled',
            'families' => 'sessions',
            'routes' => 'user',
        ],
        'member_series_audio_preferences' => [
            'columns' => 'user_id,series_id,mode,language,channels,commentary,version,created_at',
            'families' => 'preferences',
            'routes' => 'user',
        ],
        'member_series_subtitle_preferences' => [
            'columns' => 'user_id,series_id,mode,language,forced,sdh,title,version,created_at',
            'families' => 'preferences',
            'routes' => 'user',
        ],
        'movie_loves' => [
            'columns' => 'movie_id,user_id,loved_at',
            'families' => 'activity',
            'routes' => 'user',
        ],
        'notification_preferences' => [
            'columns' => 'id,user_id,category,channel,enabled,created_at',
            'families' => 'notifications',
            'routes' => 'user',
        ],
        'notifications' => [
            'columns' => 'id,public_id,user_id,category,event_type,title,body,is_read,reference_data,parameters,'
                . 'created_at',
            'families' => 'notifications',
            'routes' => 'user',
        ],
        'oauth_device_codes' => [
            'columns' => 'id,user_id,client_id,scopes,device_name,expires_at,interval,approved,denied,consumed_at,'
                . 'created_at',
            'families' => 'account,devices',
            'routes' => 'user',
        ],
        'passkeys' => [
            'columns' => 'id,public_id,user_id,name,created_at',
            'families' => 'account',
            'routes' => 'user',
        ],
        'personal_movie_collections' => [
            'columns' => 'id,public_id,user_id,name,revision',
            'families' => 'catalog',
            'routes' => 'user',
        ],
        'preference_history' => [
            'columns' => 'id,user_id,preference_type,version,payload,created_at',
            'families' => 'preferences',
            'routes' => 'user',
        ],
        'push_subscriptions' => [
            'columns' => 'id,user_id,content_encoding,user_agent,created_at',
            'families' => 'notifications',
            'routes' => 'user',
        ],
        'radio_sessions' => [
            'columns' => 'id,user_id,active_station_id,active_stream_url,state,created_at',
            'families' => 'radio',
            'routes' => 'user',
        ],
        'resume_positions' => [
            'columns' => 'id,user_id,video_id,position_seconds,reported_at,last_played_at,origin_placement_id,'
                . 'origin_episode_id,origin_movie_id',
            'families' => 'activity,catalog',
            'routes' => 'user',
        ],
        'series_viewing_progress' => [
            'columns' => 'id,user_id,series_id,last_played_at,completed_episode_id,completed_at',
            'families' => 'activity,catalog',
            'routes' => 'user',
        ],
        'song_loves' => [
            'columns' => 'song_id,user_id,loved_at',
            'families' => 'activity',
            'routes' => 'user',
        ],
        'starred_stations' => [
            'columns' => 'id,user_id,station_id,starred_at',
            'families' => 'radio',
            'routes' => 'user',
        ],
        'third_party_credentials' => [
            'columns' => 'id,public_id,user_id,provider,expires_at,meta,created_at',
            'families' => 'account',
            'routes' => 'user',
        ],
        'user_settings' => [
            'columns' => 'user_id,key,value,version',
            'families' => 'preferences',
            'routes' => 'user',
        ],
        'user_sidebar_configs' => [
            'columns' => 'id,user_id,media_type,items,created_at',
            'families' => 'preferences',
            'routes' => 'user',
        ],
        'watched_marks' => [
            'columns' => 'id,user_id,episode_id,movie_id,watched_at',
            'families' => 'activity,catalog',
            'routes' => 'user',
        ],
    ];

    public function getDescription(): string
    {
        return 'Create the application schema and its scheduled jobs.';
    }

    public function preUp(Schema $schema): void
    {
        InitialSchemaGuard::assertDatabaseEmpty($this->connection);
    }

    public function up(Schema $schema): void
    {
        // Every role and session that does not set its own time zone uses UTC. ALTER DATABASE … SET is
        // transactional and takes effect for new sessions.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                EXECUTE format('ALTER DATABASE %I SET timezone = %L', current_database(), 'UTC');
            END
            $$
            SQL);

        $this->addSql('CREATE EXTENSION IF NOT EXISTS citext');
        $this->addSql('CREATE EXTENSION IF NOT EXISTS ltree');
        $this->addSql('CREATE EXTENSION IF NOT EXISTS pg_stat_statements');
        $this->addSql('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $this->addSql('CREATE EXTENSION IF NOT EXISTS pgcrypto');
        $this->addSql('CREATE EXTENSION IF NOT EXISTS pgroonga');
        $this->addSql('CREATE EXTENSION IF NOT EXISTS "uuid-ossp"');

        $this->createAccountTables();
        $this->createOAuthTables();
        $this->createDeviceTables();
        $this->createNotificationTables();
        $this->createLibraryTables();
        $this->createMusicTables();
        $this->createVideoTables();
        $this->createPeopleTables();
        $this->createIntroAndOutroTables();
        $this->createActivityTables();
        $this->createPlaybackTables();
        $this->createDownloadTables();
        $this->createRadioTables();
        $this->createPartyTables();
        $this->createOperationsTables();
        $this->createForeignKeys();

        // The jobs are installed data, not a change an administrator made: they go in before the
        // capture triggers exist, so they publish no live update.
        $this->seedScheduledJobs();

        $this->createFunctions();
        $this->createTriggers();
    }

    private function createAccountTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE email_verification_tokens (
                user_id uuid NOT NULL,
                email citext NOT NULL,
                token_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                CONSTRAINT email_verification_tokens_pkey PRIMARY KEY (user_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_email_verification_tokens_token_hash
                ON email_verification_tokens USING btree (token_hash)
            SQL);

        // One outstanding token per guest, its SHA-256 hash only. A used token keeps its row, so
        // its link can say that it was used, until a new link replaces the row.
        $this->addSql(<<<'SQL'
            CREATE TABLE guest_setup_tokens (
                user_id uuid NOT NULL,
                token_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                used_at timestamptz,
                CONSTRAINT guest_setup_tokens_pkey PRIMARY KEY (user_id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_guest_setup_tokens_token_hash ON guest_setup_tokens USING btree (token_hash)');

        // Every field is sender input, so each one is bounded.
        $this->addSql(<<<'SQL'
            CREATE TABLE login_blocks (
                id uuid NOT NULL,
                ip_address text NOT NULL,
                email text NOT NULL,
                field_value text NOT NULL,
                user_agent text NOT NULL,
                created_at timestamptz NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT login_blocks_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_login_blocks_public_id UNIQUE (public_id),
                CONSTRAINT chk_login_blocks_email_length CHECK (char_length(email) <= 255),
                CONSTRAINT chk_login_blocks_field_value_length CHECK (char_length(field_value) <= 255),
                CONSTRAINT chk_login_blocks_ip_address_length CHECK (char_length(ip_address) <= 255),
                CONSTRAINT chk_login_blocks_user_agent_length CHECK (char_length(user_agent) <= 255)
            )
            SQL);
        // Storing a block deletes those past retention by created_at alone, and the admin list
        // orders by it.
        $this->addSql('CREATE INDEX idx_login_blocks_created_at ON login_blocks USING btree (created_at)');
        $this->addSql('CREATE INDEX idx_login_blocks_email ON login_blocks USING btree (email)');
        $this->addSql('CREATE INDEX idx_login_blocks_ip_address_created_at ON login_blocks USING btree (ip_address, created_at)');

        $this->addSql(<<<'SQL'
            CREATE TABLE passkeys (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                name text NOT NULL,
                credential_id text NOT NULL,
                data jsonb DEFAULT '{}'::jsonb NOT NULL,
                counter integer DEFAULT 0 NOT NULL,
                last_used_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT passkeys_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_passkeys_public_id UNIQUE (public_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_passkeys_user_id ON passkeys USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_passkeys_credential_id ON passkeys USING btree (credential_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE password_reset_tokens (
                user_id uuid NOT NULL,
                token_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                CONSTRAINT password_reset_tokens_pkey PRIMARY KEY (user_id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_password_reset_tokens_token_hash ON password_reset_tokens USING btree (token_hash)');

        $this->addSql(<<<'SQL'
            CREATE TABLE preference_history (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                preference_type text NOT NULL,
                version integer NOT NULL,
                payload jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT preference_history_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_preference_history_user_id_preference_type_version
                ON preference_history USING btree (user_id, preference_type, version)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE subsonic_credentials (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                password_ciphertext text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT subsonic_credentials_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_subsonic_credentials_user_id UNIQUE (user_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE third_party_credentials (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                provider text NOT NULL,
                expires_at timestamptz,
                meta jsonb DEFAULT '{}'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                access_token text,
                refresh_token text,
                CONSTRAINT third_party_credentials_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_third_party_credentials_user_id ON third_party_credentials USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_third_party_credentials_public_id ON third_party_credentials USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE user_library_access (
                user_id uuid NOT NULL,
                library_id uuid NOT NULL,
                granted_at timestamptz DEFAULT now() NOT NULL,
                CONSTRAINT user_library_access_pkey PRIMARY KEY (user_id, library_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_user_library_access_library_id ON user_library_access USING btree (library_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE user_settings (
                user_id uuid NOT NULL,
                key text NOT NULL,
                value jsonb NOT NULL,
                updated_at timestamptz DEFAULT now() NOT NULL,
                version integer,
                CONSTRAINT user_settings_pkey PRIMARY KEY (user_id, key),
                CONSTRAINT chk_user_settings_value_version CHECK (
                    (version IS NULL AND jsonb_typeof(value) IN ('boolean', 'number', 'string'))
                    OR (version IS NOT NULL AND version > 0 AND jsonb_typeof(value) IN ('object', 'array')))
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE user_sidebar_configs (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                items jsonb DEFAULT '[]'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                media_type text DEFAULT 'music' NOT NULL,
                CONSTRAINT user_sidebar_configs_pkey PRIMARY KEY (id),
                CONSTRAINT chk_user_sidebar_configs_items_size CHECK (octet_length((items)::text) <= 655360)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_user_sidebar_configs_user_id_media_type
                ON user_sidebar_configs USING btree (user_id, media_type)
            SQL);

        // pending_email is not unique: an address becomes the account's only when its verification
        // link is used, and uniqueness is checked then. A guest has no email until one is
        // confirmed, and no password when it signs in with a passkey. Every password change
        // increments credential_epoch; issuance compares the epoch captured where the credential
        // was proved with this value under the row lock and refuses when it moved.
        $this->addSql(<<<'SQL'
            CREATE TABLE users (
                id uuid NOT NULL,
                public_id text NOT NULL,
                name text NOT NULL,
                email citext,
                email_verified_at timestamptz,
                password text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                roles jsonb DEFAULT '["ROLE_USER"]'::jsonb NOT NULL,
                disabled boolean DEFAULT false NOT NULL,
                totp_secret_ciphertext bytea,
                totp_last_used_step bigint,
                pending_email text,
                credential_epoch integer DEFAULT 0 NOT NULL,
                guest boolean DEFAULT false NOT NULL,
                guest_expires_at timestamptz,
                CONSTRAINT users_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_users_public_id_trgm ON users USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE UNIQUE INDEX uniq_users_email ON users USING btree (email)');
        $this->addSql('CREATE UNIQUE INDEX uniq_users_public_id ON users USING btree (public_id)');
    }

    private function createOAuthTables(): void
    {
        // credential_epoch and grant_type have no default: each writer stamps the epoch it captured
        // and names its grant, and a rotation copies its predecessor's.
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_access_tokens (
                id uuid NOT NULL,
                chain_id uuid,
                token_id text NOT NULL,
                user_id uuid,
                client_id uuid NOT NULL,
                name text,
                scopes jsonb,
                revoked boolean DEFAULT false NOT NULL,
                expires_at timestamptz,
                last_refreshed_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                dpop_jkt text,
                credential_epoch integer NOT NULL,
                grant_type text NOT NULL,
                CONSTRAINT oauth_access_tokens_pkey PRIMARY KEY (id),
                CONSTRAINT chk_oauth_access_tokens_grant_type CHECK (
                    grant_type IN ('password', 'passkey', 'authorization_code', 'device_code'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_oauth_access_tokens_chain_id ON oauth_access_tokens USING btree (chain_id)');
        $this->addSql('CREATE INDEX idx_oauth_access_tokens_client_id ON oauth_access_tokens USING btree (client_id)');
        $this->addSql('CREATE INDEX idx_oauth_access_tokens_user_id ON oauth_access_tokens USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_access_tokens_token_id ON oauth_access_tokens USING btree (token_id)');

        // code_id holds the hex SHA-256 digest of the code, and dpop_jkt the JWK SHA-256 thumbprint
        // of the DPoP key that the token request must prove. chain_id is set when the code is
        // redeemed; presenting the redeemed code again revokes that chain.
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_auth_codes (
                id uuid NOT NULL,
                code_id text NOT NULL,
                user_id uuid NOT NULL,
                client_id uuid NOT NULL,
                scopes jsonb,
                revoked boolean DEFAULT false NOT NULL,
                expires_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                code_challenge text NOT NULL,
                code_challenge_method text NOT NULL,
                redirect_uri text NOT NULL,
                dpop_jkt text NOT NULL,
                chain_id uuid,
                credential_epoch integer NOT NULL,
                CONSTRAINT oauth_auth_codes_pkey PRIMARY KEY (id),
                CONSTRAINT chk_oauth_auth_codes_code_challenge_method CHECK (code_challenge_method = 'S256')
            )
            SQL);
        $this->addSql('CREATE INDEX idx_oauth_auth_codes_client_id ON oauth_auth_codes USING btree (client_id)');
        $this->addSql('CREATE INDEX idx_oauth_auth_codes_user_id ON oauth_auth_codes USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_auth_codes_code_id ON oauth_auth_codes USING btree (code_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_clients (
                id uuid NOT NULL,
                public_id text NOT NULL,
                name text NOT NULL,
                secret_hash text,
                provider text,
                redirect text NOT NULL,
                personal_access_client boolean DEFAULT false NOT NULL,
                password_client boolean DEFAULT false NOT NULL,
                device_client boolean DEFAULT false NOT NULL,
                confidential boolean DEFAULT false NOT NULL,
                first_party boolean DEFAULT false NOT NULL,
                revoked boolean DEFAULT false NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                user_id uuid,
                token_endpoint_auth_method text DEFAULT 'none' NOT NULL,
                jwks jsonb,
                jwks_uri text,
                CONSTRAINT oauth_clients_pkey PRIMARY KEY (id),
                CONSTRAINT chk_oauth_clients_confidential_auth_method CHECK (
                    confidential = (token_endpoint_auth_method <> 'none')),
                CONSTRAINT chk_oauth_clients_key_source_auth_method CHECK (
                    num_nonnulls(jwks, jwks_uri) = (token_endpoint_auth_method = 'private_key_jwt')::integer),
                CONSTRAINT chk_oauth_clients_personal_access_not_first_party CHECK (
                    NOT (personal_access_client AND first_party)),
                CONSTRAINT chk_oauth_clients_secret_hash_auth_method CHECK (
                    (secret_hash IS NOT NULL) = (token_endpoint_auth_method = 'client_secret_post')),
                CONSTRAINT chk_oauth_clients_secret_hash_format CHECK (secret_hash ~ '^[0-9a-f]{64}$'),
                CONSTRAINT chk_oauth_clients_token_endpoint_auth_method CHECK (
                    token_endpoint_auth_method IN ('none', 'client_secret_post', 'private_key_jwt'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_oauth_clients_public_id_trgm ON oauth_clients USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE INDEX idx_oauth_clients_user_id ON oauth_clients USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_clients_public_id ON oauth_clients USING btree (public_id)');

        // device_code holds the hex SHA-256 digest of the code.
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_device_codes (
                id uuid NOT NULL,
                device_code text NOT NULL,
                user_code text NOT NULL,
                user_id uuid,
                client_id uuid NOT NULL,
                scopes jsonb,
                verification_uri text NOT NULL,
                verification_uri_complete text,
                expires_at timestamptz,
                "interval" integer DEFAULT 5 NOT NULL,
                last_polled_at timestamptz,
                approved boolean DEFAULT false NOT NULL,
                denied boolean DEFAULT false NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                consumed_at timestamptz,
                credential_epoch integer,
                device_name text,
                CONSTRAINT oauth_device_codes_pkey PRIMARY KEY (id),
                CONSTRAINT chk_oauth_device_codes_approved_user_id CHECK ((NOT approved) OR user_id IS NOT NULL),
                CONSTRAINT chk_oauth_device_codes_consumed_approved CHECK (consumed_at IS NULL OR approved),
                CONSTRAINT chk_oauth_device_codes_single_decision CHECK (NOT (approved AND denied))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_oauth_device_codes_client_id ON oauth_device_codes USING btree (client_id)');
        $this->addSql('CREATE INDEX idx_oauth_device_codes_user_id ON oauth_device_codes USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_device_codes_device_code ON oauth_device_codes USING btree (device_code)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_device_codes_user_code ON oauth_device_codes USING btree (user_code)');

        // One row per request a client pushed. It has no user: the user exists only at the
        // decision, which sets consumed_at once. The bound on state keeps an unauthenticated caller
        // from storing more than the endpoint accepts through any other path.
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_pushed_authorization_requests (
                id uuid NOT NULL,
                request_id text NOT NULL,
                client_id uuid NOT NULL,
                redirect_uri text NOT NULL,
                scopes jsonb NOT NULL,
                state text,
                code_challenge text NOT NULL,
                code_challenge_method text NOT NULL,
                dpop_jkt text NOT NULL,
                expires_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL,
                consumed_at timestamptz,
                CONSTRAINT oauth_pushed_authorization_requests_pkey PRIMARY KEY (id),
                CONSTRAINT chk_oauth_pushed_authorization_requests_code_challenge_method CHECK (
                    code_challenge_method = 'S256'),
                CONSTRAINT chk_oauth_pushed_authorization_requests_state_length CHECK (octet_length(state) <= 1024)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_oauth_pushed_authorization_requests_client_id
                ON oauth_pushed_authorization_requests USING btree (client_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_oauth_pushed_authorization_requests_request_id
                ON oauth_pushed_authorization_requests USING btree (request_id)
            SQL);

        // token_id holds the hex SHA-256 digest of the refresh token; the token itself is never
        // stored. chain_expires_at is set when a chain starts and copied by each rotation.
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_refresh_tokens (
                id uuid NOT NULL,
                chain_id uuid,
                previous_refresh_token_id uuid,
                token_id text NOT NULL,
                access_token_id uuid NOT NULL,
                revoked boolean DEFAULT false NOT NULL,
                expires_at timestamptz,
                used_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                credential_epoch integer NOT NULL,
                chain_expires_at timestamptz NOT NULL,
                CONSTRAINT oauth_refresh_tokens_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_oauth_refresh_tokens_access_token_id ON oauth_refresh_tokens USING btree (access_token_id)');
        $this->addSql('CREATE INDEX idx_oauth_refresh_tokens_chain_id ON oauth_refresh_tokens USING btree (chain_id)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_oauth_refresh_tokens_previous_refresh_token_id
                ON oauth_refresh_tokens USING btree (previous_refresh_token_id)
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_refresh_tokens_token_id ON oauth_refresh_tokens USING btree (token_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_scopes (
                id text NOT NULL,
                description text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT oauth_scopes_pkey PRIMARY KEY (id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_token_metadata (
                id uuid NOT NULL,
                token_id uuid NOT NULL,
                user_agent text,
                device_operating_system text,
                device_name text,
                client_fingerprint text,
                session_id text,
                ip_address text,
                ip_history jsonb DEFAULT '[]'::jsonb NOT NULL,
                ip_change_count integer DEFAULT 0 NOT NULL,
                country_code text,
                city text,
                last_geo_notification_at timestamptz,
                broadcast_token text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT oauth_token_metadata_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_token_metadata_token_id ON oauth_token_metadata USING btree (token_id)');
    }

    private function createDeviceTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE companion_associations (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                device_id uuid NOT NULL,
                name text NOT NULL,
                credential_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                last_seen_at timestamptz,
                revoked_at timestamptz,
                CONSTRAINT companion_associations_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_companion_associations_credential_hash UNIQUE (credential_hash),
                CONSTRAINT uniq_companion_associations_device_id UNIQUE (device_id),
                CONSTRAINT uniq_companion_associations_id_user_id UNIQUE (id, user_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_companion_associations_user_id ON companion_associations USING btree (user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE companion_pairing_codes (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                code_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                consumed_at timestamptz,
                CONSTRAINT companion_pairing_codes_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_companion_pairing_codes_code_hash UNIQUE (code_hash)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_companion_pairing_codes_user_id ON companion_pairing_codes USING btree (user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE devices (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                device_id uuid NOT NULL,
                name text,
                last_seen_at timestamptz,
                created_at timestamptz NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT devices_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_devices_public_id UNIQUE (public_id),
                CONSTRAINT uniq_devices_public_id_user_id UNIQUE (public_id, user_id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_devices_user_id_device_id ON devices USING btree (user_id, device_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE eq_device_profiles (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                name text NOT NULL,
                icon text DEFAULT 'custom' NOT NULL,
                device_id text,
                payload jsonb DEFAULT '{}'::jsonb NOT NULL,
                is_default boolean DEFAULT false NOT NULL,
                sort_order integer DEFAULT 0 NOT NULL,
                version integer DEFAULT 1 NOT NULL,
                created_at timestamptz DEFAULT now() NOT NULL,
                updated_at timestamptz DEFAULT now() NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT eq_device_profiles_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_eq_device_profiles_public_id UNIQUE (public_id),
                CONSTRAINT uniq_eq_device_profiles_public_id_user_id UNIQUE (public_id, user_id),
                CONSTRAINT chk_eq_device_profiles_device_id_length CHECK (char_length(device_id) <= 255),
                CONSTRAINT chk_eq_device_profiles_payload_size CHECK (octet_length((payload)::text) <= 655360)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_eq_device_profiles_user_id_name ON eq_device_profiles USING btree (user_id, name)');

        $this->addSql(<<<'SQL'
            CREATE TABLE eq_output_assignments (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                device_public_id text NOT NULL,
                output_key text NOT NULL,
                label text NOT NULL,
                profile_public_id text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT eq_output_assignments_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_eq_output_assignments_public_id UNIQUE (public_id),
                CONSTRAINT uniq_eq_output_assignments_user_id_device_public_id_label UNIQUE (
                    user_id, device_public_id, label),
                CONSTRAINT uniq_eq_output_assignments_user_id_device_public_id_output_key UNIQUE (
                    user_id, device_public_id, output_key),
                CONSTRAINT chk_eq_output_assignments_label CHECK (length(label) BETWEEN 1 AND 255 AND btrim(label) <> ''),
                CONSTRAINT chk_eq_output_assignments_output_key CHECK (
                    length(output_key) BETWEEN 1 AND 255 AND btrim(output_key) <> '')
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_eq_output_assignments_device_public_id_user_id
                ON eq_output_assignments USING btree (device_public_id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_eq_output_assignments_profile_public_id_user_id
                ON eq_output_assignments USING btree (profile_public_id, user_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE eq_profile_recoveries (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                recovery_key uuid NOT NULL,
                fingerprint text NOT NULL,
                profile_public_id text NOT NULL,
                response jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT eq_profile_recoveries_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_eq_profile_recoveries_user_id_recovery_key UNIQUE (user_id, recovery_key)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE pairing_sessions (
                id uuid NOT NULL,
                public_id text NOT NULL,
                server_id uuid NOT NULL,
                server_public_id text NOT NULL,
                server_url text NOT NULL,
                server_name text NOT NULL,
                pairing_code text NOT NULL,
                method text NOT NULL,
                expires_at timestamptz,
                completed_at timestamptz,
                expired_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT pairing_sessions_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_pairing_sessions_server_id ON pairing_sessions USING btree (server_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_pairing_sessions_pairing_code ON pairing_sessions USING btree (pairing_code)');
        $this->addSql('CREATE UNIQUE INDEX uniq_pairing_sessions_public_id ON pairing_sessions USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE receiver_playback_grants (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                session_id uuid NOT NULL,
                destination_id uuid NOT NULL,
                media_kind text NOT NULL,
                media_public_id text NOT NULL,
                delivery jsonb NOT NULL,
                token_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                renewed_at timestamptz,
                expires_at timestamptz NOT NULL,
                revoked_at timestamptz,
                renewal_token_hash text,
                CONSTRAINT receiver_playback_grants_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_receiver_playback_grants_renewal_token_hash UNIQUE (renewal_token_hash),
                CONSTRAINT uniq_receiver_playback_grants_token_hash UNIQUE (token_hash),
                CONSTRAINT receiver_playback_grants_media_kind_check CHECK (media_kind IN ('song', 'video'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_receiver_playback_grants_destination_id_user_id
                ON receiver_playback_grants USING btree (destination_id, user_id)
            SQL);
        $this->addSql('CREATE INDEX idx_receiver_playback_grants_expires_at ON receiver_playback_grants USING btree (expires_at)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_receiver_playback_grants_user_id_session_id
                ON receiver_playback_grants USING btree (user_id, session_id)
            SQL);
    }

    private function createNotificationTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE notification_preferences (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                category text NOT NULL,
                channel text NOT NULL,
                enabled boolean DEFAULT true NOT NULL,
                created_at timestamptz DEFAULT now() NOT NULL,
                updated_at timestamptz DEFAULT now() NOT NULL,
                CONSTRAINT notification_preferences_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_notification_preferences_user_id_category_channel
                ON notification_preferences USING btree (user_id, category, channel)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE notifications (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                category text NOT NULL,
                event_type text NOT NULL,
                title text NOT NULL,
                body text NOT NULL,
                is_read boolean DEFAULT false NOT NULL,
                reference_data jsonb,
                created_at timestamptz DEFAULT now() NOT NULL,
                parameters jsonb,
                CONSTRAINT notifications_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_notifications_user_id_created_at ON notifications USING btree (user_id, created_at DESC)');
        $this->addSql('CREATE INDEX idx_notifications_user_id_is_read ON notifications USING btree (user_id, is_read)');
        $this->addSql('CREATE UNIQUE INDEX uniq_notifications_public_id ON notifications USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE push_subscriptions (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                endpoint text NOT NULL,
                public_key text NOT NULL,
                auth_key text NOT NULL,
                content_encoding text NOT NULL,
                user_agent text,
                created_at timestamptz NOT NULL,
                CONSTRAINT push_subscriptions_pkey PRIMARY KEY (id),
                CONSTRAINT chk_push_subscriptions_auth_key_length CHECK (char_length(auth_key) <= 64),
                CONSTRAINT chk_push_subscriptions_endpoint_length CHECK (char_length(endpoint) <= 2048),
                CONSTRAINT chk_push_subscriptions_public_key_length CHECK (char_length(public_key) <= 128),
                CONSTRAINT chk_push_subscriptions_user_agent_length CHECK (char_length(user_agent) <= 255)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_push_subscriptions_user_id ON push_subscriptions USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_push_subscriptions_endpoint ON push_subscriptions USING btree (endpoint)');

        $this->addSql(<<<'SQL'
            CREATE TABLE webhook_delivery_logs (
                id uuid NOT NULL,
                webhook_id uuid NOT NULL,
                notification_id text NOT NULL,
                status text NOT NULL,
                http_status_code integer,
                attempt integer NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT webhook_delivery_logs_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_webhook_delivery_logs_webhook_id ON webhook_delivery_logs USING btree (webhook_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE webhooks (
                id uuid NOT NULL,
                url text NOT NULL,
                category_filter jsonb,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                encrypted_secret text NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT webhooks_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_webhooks_public_id UNIQUE (public_id)
            )
            SQL);
    }

    private function createLibraryTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE genre_album (
                id uuid NOT NULL,
                genre_id uuid NOT NULL,
                album_id uuid NOT NULL,
                CONSTRAINT genre_album_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_genre_album_album_id ON genre_album USING btree (album_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_genre_album_genre_id_album_id ON genre_album USING btree (genre_id, album_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE genre_movie (
                id uuid NOT NULL,
                genre_id uuid NOT NULL,
                movie_id uuid NOT NULL,
                CONSTRAINT genre_movie_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_genre_movie_movie_id ON genre_movie USING btree (movie_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_genre_movie_genre_id_movie_id ON genre_movie USING btree (genre_id, movie_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE genre_song (
                id uuid NOT NULL,
                genre_id uuid NOT NULL,
                song_id uuid NOT NULL,
                "position" integer,
                CONSTRAINT genre_song_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_genre_song_song_id ON genre_song USING btree (song_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_genre_song_genre_id_song_id ON genre_song USING btree (genre_id, song_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE genres (
                id uuid NOT NULL,
                parent_id uuid,
                name text NOT NULL,
                slug text NOT NULL,
                mbid text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT genres_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_genres_public_id UNIQUE (public_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_genres_name_pgroonga ON genres
                USING pgroonga (name) WITH (
                    plugins='token_filters/stem', tokenizer='TokenNgram', normalizer='NormalizerAuto',
                    token_filters='TokenFilterStem')
            SQL);
        $this->addSql('CREATE INDEX idx_genres_parent_id ON genres USING btree (parent_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_genres_name_lower ON genres USING btree (lower(name))');
        $this->addSql('CREATE UNIQUE INDEX uniq_genres_slug ON genres USING btree (slug)');

        $this->addSql(<<<'SQL'
            CREATE TABLE images (
                id uuid NOT NULL,
                path text NOT NULL,
                extension text NOT NULL,
                mime_type text NOT NULL,
                blurhash text,
                public_id text NOT NULL,
                size integer NOT NULL,
                width integer NOT NULL,
                height integer NOT NULL,
                imageable_type text NOT NULL,
                album_id uuid,
                artist_id uuid,
                playlist_id uuid,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                library_id uuid,
                CONSTRAINT images_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_images_album_id ON images USING btree (album_id)');
        $this->addSql('CREATE INDEX idx_images_artist_id ON images USING btree (artist_id)');
        $this->addSql('CREATE INDEX idx_images_imageable ON images USING btree (imageable_type, album_id, artist_id, playlist_id)');
        $this->addSql('CREATE INDEX idx_images_library_id ON images USING btree (library_id)');
        $this->addSql('CREATE INDEX idx_images_playlist_id ON images USING btree (playlist_id)');
        $this->addSql('CREATE INDEX idx_images_public_id_trgm ON images USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE UNIQUE INDEX uniq_images_public_id ON images USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE libraries (
                id uuid NOT NULL,
                name text NOT NULL,
                slug text NOT NULL,
                path text NOT NULL,
                type text NOT NULL,
                sort_order integer DEFAULT 0 NOT NULL,
                last_scan timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                scan_status text,
                filesystem_type text DEFAULT 'local' NOT NULL,
                claim_id uuid,
                claim_expires_at timestamptz,
                claim_kind text,
                public_id text NOT NULL,
                intro_analysis_enabled boolean DEFAULT false NOT NULL,
                CONSTRAINT libraries_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_libraries_public_id UNIQUE (public_id),
                CONSTRAINT chk_libraries_claim CHECK (
                    ((claim_id IS NULL) = (claim_expires_at IS NULL)) AND ((claim_id IS NULL) = (claim_kind IS NULL))
                    AND (claim_kind IS NULL OR claim_kind IN ('scan', 'delete'))
                    AND ((NOT (claim_kind IS DISTINCT FROM 'scan')) = (NOT (scan_status IS DISTINCT FROM 'scanning')))),
                CONSTRAINT chk_libraries_intro_analysis_type CHECK ((NOT intro_analysis_enabled) OR type = 'tv_show')
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_libraries_claim_id ON libraries USING btree (claim_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_libraries_slug ON libraries USING btree (slug)');

        $this->addSql(<<<'SQL'
            CREATE TABLE library_disc_backups (
                id uuid NOT NULL,
                library_id uuid NOT NULL,
                relative_path text NOT NULL,
                candidate_kind text NOT NULL,
                observed_present boolean DEFAULT true NOT NULL,
                probe_metadata jsonb,
                CONSTRAINT library_disc_backups_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_library_disc_backups_library_id_relative_path
                ON library_disc_backups USING btree (library_id, relative_path)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE library_file_index (
                id uuid NOT NULL,
                library_id uuid NOT NULL,
                path text NOT NULL,
                hash text NOT NULL,
                size bigint NOT NULL,
                extension text NOT NULL,
                modified_at bigint NOT NULL,
                discovered_at timestamptz NOT NULL,
                available boolean DEFAULT true NOT NULL,
                CONSTRAINT library_file_index_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_library_file_index_library_id_path ON library_file_index USING btree (library_id, path)');

        $this->addSql(<<<'SQL'
            CREATE TABLE library_provider_orders (
                library_id uuid NOT NULL,
                provider_ids jsonb NOT NULL,
                CONSTRAINT library_provider_orders_pkey PRIMARY KEY (library_id),
                CONSTRAINT chk_library_provider_orders_provider_ids_array CHECK (jsonb_typeof(provider_ids) = 'array')
            )
            SQL);
    }

    private function createMusicTables(): void
    {
        // Its own table, because a column on albums would publish an admin-only mark to every
        // library reader. A run claims a request with an ID and an expiry beside the due time, and
        // a request made while the claim lasts waits in next_due_at.
        $this->addSql(<<<'SQL'
            CREATE TABLE album_match_states (
                album_id uuid NOT NULL,
                state text NOT NULL,
                source text NOT NULL,
                due_at timestamptz NOT NULL,
                reason text,
                checked_song_count integer,
                checked_at timestamptz,
                best_score smallint,
                claim_id uuid,
                claim_expires_at timestamptz,
                next_due_at timestamptz,
                CONSTRAINT album_match_states_pkey PRIMARY KEY (album_id),
                CONSTRAINT chk_album_match_states_claim CHECK (
                    ((claim_id IS NULL) = (claim_expires_at IS NULL)) AND (claim_id IS NULL OR state = 'requested')
                    AND (next_due_at IS NULL OR claim_id IS NOT NULL)),
                CONSTRAINT chk_album_match_states_reason CHECK (
                    reason IN (
                        'no_candidates', 'low_score', 'close_runner_up', 'track_count_differs', 'track_lengths_differ')),
                CONSTRAINT chk_album_match_states_review CHECK (
                    state <> 'needs_review' OR (reason IS NOT NULL AND checked_at IS NOT NULL)),
                CONSTRAINT chk_album_match_states_source CHECK (source IN ('ingest', 'admin')),
                CONSTRAINT chk_album_match_states_state CHECK (state IN ('requested', 'needs_review'))
            )
            SQL);
        // The matcher takes the oldest due request first.
        $this->addSql('CREATE INDEX idx_album_match_states_state_due_at ON album_match_states USING btree (state, due_at)');

        $this->addSql(<<<'SQL'
            CREATE TABLE albums (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                title text NOT NULL,
                type text NOT NULL,
                mbid text,
                discogs_id text,
                spotify_id text,
                year integer,
                label text,
                catalog_number text,
                barcode text,
                country text,
                language text,
                disambiguation text,
                annotation text,
                locked_fields jsonb DEFAULT '{}'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                cover_image_id uuid,
                merged_from jsonb DEFAULT '[]'::jsonb NOT NULL,
                release_mbid text,
                matched_at timestamptz,
                CONSTRAINT albums_pkey PRIMARY KEY (id),
                CONSTRAINT chk_albums_release_mbid_format CHECK (
                    release_mbid ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$')
            )
            SQL);
        $this->addSql('CREATE INDEX idx_albums_cover_image_id ON albums USING btree (cover_image_id)');
        $this->addSql('CREATE INDEX idx_albums_cover_image_null ON albums USING btree (id) WHERE cover_image_id IS NULL');
        $this->addSql('CREATE INDEX idx_albums_library_id ON albums USING btree (library_id)');
        $this->addSql('CREATE INDEX idx_albums_public_id_trgm ON albums USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE INDEX idx_albums_title ON albums USING btree (title)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_albums_title_pgroonga ON albums
                USING pgroonga (title) WITH (
                    plugins='token_filters/stem', tokenizer='TokenNgram', normalizer='NormalizerAuto',
                    token_filters='TokenFilterStem')
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_albums_public_id ON albums USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE artist_album (
                id uuid NOT NULL,
                artist_id uuid NOT NULL,
                album_id uuid NOT NULL,
                role text,
                credited_name text NOT NULL,
                CONSTRAINT artist_album_pkey PRIMARY KEY (id),
                CONSTRAINT chk_artist_album_credited_name_not_blank CHECK (btrim(credited_name) <> '')
            )
            SQL);
        $this->addSql('CREATE INDEX idx_artist_album_album_id ON artist_album USING btree (album_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_artist_album_artist_id_album_id_role
                ON artist_album USING btree (artist_id, album_id, role)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE artist_song (
                id uuid NOT NULL,
                artist_id uuid NOT NULL,
                song_id uuid NOT NULL,
                role text,
                credited_name text NOT NULL,
                CONSTRAINT artist_song_pkey PRIMARY KEY (id),
                CONSTRAINT chk_artist_song_credited_name_not_blank CHECK (btrim(credited_name) <> '')
            )
            SQL);
        $this->addSql('CREATE INDEX idx_artist_song_song_id ON artist_song USING btree (song_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_artist_song_artist_id_song_id_role
                ON artist_song USING btree (artist_id, song_id, role)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE artists (
                id uuid NOT NULL,
                public_id text NOT NULL,
                name text NOT NULL,
                country text,
                gender text,
                type text,
                life_span_begin date,
                life_span_end date,
                disambiguation text,
                sort_name text,
                biography text,
                mbid text,
                discogs_id text,
                spotify_id text,
                locked_fields jsonb DEFAULT '{}'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                cover_image_id uuid,
                CONSTRAINT artists_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_artists_cover_image_id ON artists USING btree (cover_image_id)');
        $this->addSql('CREATE INDEX idx_artists_name ON artists USING btree (name)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_artists_name_pgroonga ON artists
                USING pgroonga (name) WITH (
                    plugins='token_filters/stem', tokenizer='TokenNgram', normalizer='NormalizerAuto',
                    token_filters='TokenFilterStem')
            SQL);
        $this->addSql('CREATE INDEX idx_artists_public_id_trgm ON artists USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE UNIQUE INDEX uniq_artists_mbid ON artists USING btree (mbid)');
        $this->addSql('CREATE UNIQUE INDEX uniq_artists_public_id ON artists USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE lyrics (
                id uuid NOT NULL,
                song_id uuid NOT NULL,
                plain_lyrics text,
                synced_lyrics text,
                source text NOT NULL,
                source_url text,
                lrclib_id integer,
                is_instrumental boolean DEFAULT false NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT lyrics_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_lyrics_song_id ON lyrics USING btree (song_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE playlist_collaborators (
                id uuid NOT NULL,
                playlist_id uuid NOT NULL,
                user_id uuid NOT NULL,
                role text DEFAULT 'editor' NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT playlist_collaborators_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_playlist_collaborators_user_id ON playlist_collaborators USING btree (user_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_playlist_collaborators_playlist_id_user_id
                ON playlist_collaborators USING btree (playlist_id, user_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE playlist_song (
                id uuid NOT NULL,
                playlist_id uuid NOT NULL,
                song_id uuid NOT NULL,
                "position" integer DEFAULT 0 NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT playlist_song_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_playlist_song_song_id ON playlist_song USING btree (song_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_playlist_song_playlist_id_song_id ON playlist_song USING btree (playlist_id, song_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE playlist_statistics (
                id uuid NOT NULL,
                playlist_id uuid NOT NULL,
                views integer DEFAULT 0 NOT NULL,
                plays integer DEFAULT 0 NOT NULL,
                shares integer DEFAULT 0 NOT NULL,
                favorites integer DEFAULT 0 NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT playlist_statistics_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_playlist_statistics_playlist_id ON playlist_statistics USING btree (playlist_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE playlists (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                name text NOT NULL,
                description text,
                is_public boolean DEFAULT false NOT NULL,
                is_collaborative boolean DEFAULT false NOT NULL,
                is_smart boolean DEFAULT false NOT NULL,
                smart_rules jsonb DEFAULT '{}'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                persistence_version integer DEFAULT 0 NOT NULL,
                CONSTRAINT playlists_pkey PRIMARY KEY (id),
                CONSTRAINT chk_playlists_description_length CHECK (char_length(description) <= 2000),
                CONSTRAINT chk_playlists_name_length CHECK (char_length(name) <= 255),
                CONSTRAINT chk_playlists_persistence_version CHECK (persistence_version >= 0),
                CONSTRAINT chk_playlists_smart_rules_size CHECK (octet_length((smart_rules)::text) <= 81920)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_playlists_public_id_trgm ON playlists USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE INDEX idx_playlists_user_id ON playlists USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_playlists_public_id ON playlists USING btree (public_id)');

        // match_checked_at marks the songs a match compared. A watermark on the album would miss a
        // song committed while a match runs.
        $this->addSql(<<<'SQL'
            CREATE TABLE songs (
                id uuid NOT NULL,
                public_id text NOT NULL,
                album_id uuid NOT NULL,
                title text NOT NULL,
                path text NOT NULL,
                size bigint NOT NULL,
                mime_type text NOT NULL,
                length double precision,
                lyrics text,
                track integer,
                disc integer,
                year integer,
                comment text,
                hash text,
                bitrate integer,
                sample_rate integer,
                channels integer,
                codec text,
                explicit boolean DEFAULT false NOT NULL,
                energy double precision,
                danceability double precision,
                valence double precision,
                acousticness double precision,
                instrumentalness double precision,
                liveness double precision,
                spechiness double precision,
                loudness double precision,
                mbid text,
                discogs_id text,
                spotify_id text,
                locked_fields jsonb DEFAULT '{}'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                container_format text,
                stream_index integer,
                matched_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                match_checked_at timestamptz,
                CONSTRAINT songs_pkey PRIMARY KEY (id),
                CONSTRAINT chk_songs_stream_index CHECK (stream_index IS NULL OR stream_index >= 0)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_songs_album_id ON songs USING btree (album_id)');
        $this->addSql('CREATE INDEX idx_songs_hash ON songs USING btree (hash)');
        // An import finds the song stored at a retagged file's path.
        $this->addSql('CREATE INDEX idx_songs_path ON songs USING btree (path)');
        $this->addSql('CREATE INDEX idx_songs_public_id_trgm ON songs USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE INDEX idx_songs_title_id ON songs USING btree (title, id)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_songs_title_pgroonga ON songs
                USING pgroonga (title) WITH (
                    plugins='token_filters/stem', tokenizer='TokenNgram', normalizer='NormalizerAuto',
                    token_filters='TokenFilterStem')
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_songs_public_id ON songs USING btree (public_id)');
    }

    private function createVideoTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE movie_collections (
                id uuid NOT NULL,
                tmdb_collection_id integer NOT NULL,
                name text NOT NULL,
                overview text,
                poster_path text,
                backdrop_path text,
                CONSTRAINT movie_collections_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_movie_collections_tmdb_collection_id
                ON movie_collections USING btree (tmdb_collection_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE movie_video (
                id uuid NOT NULL,
                movie_id uuid NOT NULL,
                video_id uuid NOT NULL,
                sort_order integer DEFAULT 0 NOT NULL,
                CONSTRAINT movie_video_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_movie_video_movie_id ON movie_video USING btree (movie_id)');
        $this->addSql('CREATE INDEX idx_movie_video_video_id ON movie_video USING btree (video_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE movies (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                title text NOT NULL,
                year integer,
                summary text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                tmdb_id integer,
                imdb_id text,
                overview text,
                tagline text,
                poster_url text,
                backdrop_url text,
                runtime integer,
                rating double precision,
                original_language text,
                tmdb_collection_id integer,
                collection_name text,
                locked_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                matched_provider text,
                provider_id text,
                external_ids jsonb DEFAULT '{}'::jsonb NOT NULL,
                hand_matched boolean DEFAULT false NOT NULL,
                release_date date,
                CONSTRAINT movies_pkey PRIMARY KEY (id),
                CONSTRAINT chk_movies_match_identity CHECK ((matched_provider IS NULL) = (provider_id IS NULL))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_movies_library_id ON movies USING btree (library_id)');
        $this->addSql('CREATE INDEX idx_movies_public_id_trgm ON movies USING gin (public_id gin_trgm_ops)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_movies_title_pgroonga ON movies
                USING pgroonga (title) WITH (
                    plugins='token_filters/stem', tokenizer='TokenNgram', normalizer='NormalizerAuto',
                    token_filters='TokenFilterStem')
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_movies_public_id ON movies USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE personal_movie_collection_items (
                collection_id uuid NOT NULL,
                movie_id uuid NOT NULL,
                "position" integer NOT NULL,
                CONSTRAINT personal_movie_collection_items_pkey PRIMARY KEY (collection_id, movie_id),
                CONSTRAINT chk_personal_movie_collection_items_position CHECK ("position" >= 0)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_personal_movie_collection_items_collection_id_position
                ON personal_movie_collection_items USING btree (collection_id, "position")
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_personal_movie_collection_items_movie_id
                ON personal_movie_collection_items USING btree (movie_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE personal_movie_collections (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                name text NOT NULL,
                revision integer NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT personal_movie_collections_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_personal_movie_collections_public_id UNIQUE (public_id),
                CONSTRAINT chk_personal_movie_collections_name_length CHECK (
                    (char_length(btrim(name)) >= 1) AND (char_length(btrim(name)) <= 255)),
                CONSTRAINT chk_personal_movie_collections_revision CHECK (revision > 0)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_personal_movie_collections_user_id ON personal_movie_collections USING btree (user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE tv_episodes (
                id uuid NOT NULL,
                public_id text NOT NULL,
                series_id uuid NOT NULL,
                season_id uuid,
                episode_number integer,
                absolute_number integer,
                provider_id text,
                external_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
                name text NOT NULL,
                overview text,
                still_url text,
                air_date date,
                retired boolean DEFAULT false NOT NULL,
                provider_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                locked_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                CONSTRAINT tv_episodes_pkey PRIMARY KEY (id),
                CONSTRAINT chk_tv_episodes_numbering CHECK (
                    ((season_id IS NULL) = (episode_number IS NULL)) AND (episode_number IS NULL OR episode_number > 0)
                    AND (absolute_number IS NULL OR absolute_number > 0))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_tv_episodes_series_id ON tv_episodes USING btree (series_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_tv_episodes_public_id ON tv_episodes USING btree (public_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_tv_episodes_season_id_episode_number
                ON tv_episodes USING btree (season_id, episode_number)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE tv_seasons (
                id uuid NOT NULL,
                public_id text NOT NULL,
                series_id uuid NOT NULL,
                season_number integer NOT NULL,
                name text,
                overview text,
                poster_url text,
                provider_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                locked_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                CONSTRAINT tv_seasons_pkey PRIMARY KEY (id),
                CONSTRAINT chk_tv_seasons_season_number CHECK (season_number >= 0)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_tv_seasons_public_id ON tv_seasons USING btree (public_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_tv_seasons_series_id_season_number ON tv_seasons USING btree (series_id, season_number)');

        $this->addSql(<<<'SQL'
            CREATE TABLE tv_series (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                folder_path text NOT NULL,
                name text NOT NULL,
                year integer,
                matched_provider text,
                provider_id text,
                external_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
                ordering text DEFAULT 'aired' NOT NULL,
                hand_matched boolean DEFAULT false NOT NULL,
                overview text,
                poster_url text,
                backdrop_url text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                provider_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                locked_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
                CONSTRAINT tv_series_pkey PRIMARY KEY (id),
                CONSTRAINT chk_tv_series_ordering CHECK (btrim(ordering) <> ''),
                CONSTRAINT chk_tv_series_provider CHECK ((matched_provider IS NULL) = (provider_id IS NULL))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_tv_series_library_id_folder_path ON tv_series USING btree (library_id, folder_path)');
        $this->addSql('CREATE UNIQUE INDEX uniq_tv_series_public_id ON tv_series USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE video_disc_titles (
                video_id uuid NOT NULL,
                disc_backup_id uuid NOT NULL,
                title_key text NOT NULL,
                source_revision text NOT NULL,
                CONSTRAINT video_disc_titles_pkey PRIMARY KEY (video_id),
                CONSTRAINT chk_video_disc_titles_source_revision CHECK (source_revision ~ '^[0-9a-f]{16}$'),
                CONSTRAINT chk_video_disc_titles_title_key CHECK (
                    title_key ~ '^(dvd:title:[1-9][0-9]{0,4}|bluray:playlist:[0-9]{5})$')
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_video_disc_titles_disc_backup_id_title_key
                ON video_disc_titles USING btree (disc_backup_id, title_key)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE video_match_states (
                id uuid NOT NULL,
                series_id uuid,
                movie_id uuid,
                status text NOT NULL,
                source text NOT NULL,
                due_at timestamptz NOT NULL,
                claim_id uuid,
                claim_expires_at timestamptz,
                next_due_at timestamptz,
                reason text,
                best_score smallint,
                checked_at timestamptz,
                CONSTRAINT video_match_states_pkey PRIMARY KEY (id),
                CONSTRAINT chk_video_match_states_claim CHECK (
                    ((claim_id IS NULL) = (claim_expires_at IS NULL)) AND (claim_id IS NULL OR status = 'requested')
                    AND (next_due_at IS NULL OR claim_id IS NOT NULL)),
                CONSTRAINT chk_video_match_states_reason CHECK (
                    reason IN (
                        'no_candidates', 'low_score', 'close_runner_up', 'duplicate_in_library', 'duplicate_file',
                        'episode_collision', 'name_disagreement', 'login_failed', 'unavailable', 'provider_paused',
                        'refused', 'ordering_unavailable')),
                CONSTRAINT chk_video_match_states_review CHECK (
                    status <> 'needs_review' OR (reason IS NOT NULL AND checked_at IS NOT NULL)),
                CONSTRAINT chk_video_match_states_score CHECK (best_score >= 0 AND best_score <= 100),
                CONSTRAINT chk_video_match_states_source CHECK (source IN ('ingest', 'admin')),
                CONSTRAINT chk_video_match_states_status CHECK (
                    status IN ('requested', 'matched', 'needs_review', 'awaiting_provider')),
                CONSTRAINT chk_video_match_states_target CHECK ((series_id IS NULL) <> (movie_id IS NULL))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_video_match_states_status_due_at_id ON video_match_states USING btree (status, due_at, id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_video_match_states_movie_id ON video_match_states USING btree (movie_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_video_match_states_series_id ON video_match_states USING btree (series_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE video_placement_episode (
                id uuid NOT NULL,
                placement_id uuid NOT NULL,
                episode_id uuid NOT NULL,
                sort_order integer NOT NULL,
                CONSTRAINT video_placement_episode_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_video_placement_episode_episode_id ON video_placement_episode USING btree (episode_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_video_placement_episode_placement_id_episode_id
                ON video_placement_episode USING btree (placement_id, episode_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE video_placements (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                video_id uuid NOT NULL,
                series_id uuid,
                movie_id uuid,
                relative_path text NOT NULL,
                raw_parse jsonb DEFAULT '[]'::jsonb NOT NULL,
                extra_kind text,
                assigned boolean DEFAULT false NOT NULL,
                review_reason text,
                sort_order integer DEFAULT 0 NOT NULL,
                created_at timestamptz NOT NULL,
                review_checked_at timestamptz,
                CONSTRAINT video_placements_pkey PRIMARY KEY (id),
                CONSTRAINT chk_video_placements_owner CHECK (
                    ((series_id IS NOT NULL)::integer + (movie_id IS NOT NULL)::integer) = 1)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_video_placements_movie_id ON video_placements USING btree (movie_id)');
        $this->addSql('CREATE INDEX idx_video_placements_series_id ON video_placements USING btree (series_id)');
        $this->addSql('CREATE INDEX idx_video_placements_video_id ON video_placements USING btree (video_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_video_placements_library_id_video_id
                ON video_placements USING btree (library_id, video_id)
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_video_placements_public_id ON video_placements USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE video_provider_pauses (
                provider text NOT NULL,
                failure_kind text NOT NULL,
                failure_count smallint NOT NULL,
                retry_at timestamptz NOT NULL,
                CONSTRAINT video_provider_pauses_pkey PRIMARY KEY (provider),
                CONSTRAINT chk_video_provider_pauses_failure_count CHECK (failure_count >= 1 AND failure_count <= 4)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE videos (
                id uuid NOT NULL,
                public_id text NOT NULL,
                path text NOT NULL,
                hash text NOT NULL,
                duration integer,
                height integer,
                width integer,
                video_bitrate integer,
                framerate integer,
                probe jsonb DEFAULT '{}'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT videos_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_videos_hash ON videos USING btree (hash)');
        $this->addSql('CREATE UNIQUE INDEX uniq_videos_public_id ON videos USING btree (public_id)');
    }

    private function createPeopleTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE episode_person_credit_state (
                episode_id uuid NOT NULL,
                cast_initialized boolean DEFAULT false NOT NULL,
                crew_initialized boolean DEFAULT false NOT NULL,
                CONSTRAINT episode_person_credit_state_pkey PRIMARY KEY (episode_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE episode_person_credits (
                id uuid NOT NULL,
                episode_id uuid NOT NULL,
                person_id uuid NOT NULL,
                category text NOT NULL,
                role text NOT NULL,
                job text NOT NULL,
                character_name text,
                department text,
                credited_name text,
                billing_order integer,
                provider_credit_id text,
                credit_key text NOT NULL,
                CONSTRAINT episode_person_credits_pkey PRIMARY KEY (id),
                CONSTRAINT chk_episode_person_credits_category CHECK (category IN ('cast', 'crew'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_episode_person_credits_person_id ON episode_person_credits USING btree (person_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_episode_person_credits_episode_id_credit_key
                ON episode_person_credits USING btree (episode_id, credit_key)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE movie_person_credit_state (
                movie_id uuid NOT NULL,
                cast_initialized boolean DEFAULT false NOT NULL,
                crew_initialized boolean DEFAULT false NOT NULL,
                directors_initialized boolean DEFAULT false NOT NULL,
                CONSTRAINT movie_person_credit_state_pkey PRIMARY KEY (movie_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE movie_person_credits (
                id uuid NOT NULL,
                movie_id uuid NOT NULL,
                person_id uuid NOT NULL,
                category text NOT NULL,
                role text NOT NULL,
                job text NOT NULL,
                character_name text,
                department text,
                credited_name text,
                billing_order integer,
                provider_credit_id text,
                credit_key text NOT NULL,
                CONSTRAINT movie_person_credits_pkey PRIMARY KEY (id),
                CONSTRAINT chk_movie_person_credits_category CHECK (category IN ('cast', 'crew')),
                CONSTRAINT chk_movie_person_credits_credit_key CHECK (credit_key <> ''),
                CONSTRAINT chk_movie_person_credits_role CHECK (role <> '')
            )
            SQL);
        $this->addSql('CREATE INDEX idx_movie_person_credits_person_id ON movie_person_credits USING btree (person_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_movie_person_credits_movie_id_credit_key
                ON movie_person_credits USING btree (movie_id, credit_key)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE people (
                id uuid NOT NULL,
                public_id text NOT NULL,
                name text NOT NULL,
                profile_url text,
                image_id uuid,
                biography text,
                aliases jsonb DEFAULT '[]'::jsonb NOT NULL,
                birth_date date,
                birth_precision smallint,
                death_date date,
                death_precision smallint,
                is_deceased boolean DEFAULT false NOT NULL,
                birthplace text,
                sex text,
                gender text,
                profile_overrides jsonb DEFAULT '{}'::jsonb NOT NULL,
                CONSTRAINT people_pkey PRIMARY KEY (id),
                CONSTRAINT chk_people_birth_precision CHECK (
                    (birth_date IS NULL AND birth_precision IS NULL)
                    OR (birth_date IS NOT NULL AND birth_precision IS NOT NULL AND (birth_precision = ANY (ARRAY[1, 2, 3])))),
                CONSTRAINT chk_people_death_precision CHECK (
                    (death_date IS NULL AND death_precision IS NULL)
                    OR (death_date IS NOT NULL AND death_precision IS NOT NULL AND (death_precision = ANY (ARRAY[1, 2, 3]))))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_people_image_id ON people USING btree (image_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_people_public_id ON people USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE person_artist_links (
                artist_id uuid NOT NULL,
                person_id uuid,
                artist_mbid text,
                managed_by_operator boolean DEFAULT false NOT NULL,
                CONSTRAINT person_artist_links_pkey PRIMARY KEY (artist_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_person_artist_links_person_id ON person_artist_links USING btree (person_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE person_external_ids (
                namespace text NOT NULL,
                external_id text NOT NULL,
                person_id uuid NOT NULL,
                source text NOT NULL,
                profile_fetched_at timestamptz,
                profile_claimed_until timestamptz,
                CONSTRAINT person_external_ids_pkey PRIMARY KEY (namespace, external_id),
                CONSTRAINT chk_person_external_ids_external_id CHECK (external_id <> ''),
                CONSTRAINT chk_person_external_ids_namespace CHECK (
                    namespace IN ('tmdb_person', 'tvdb_person', 'musicbrainz_artist', 'apple_music_artist', 'imdb_name'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_person_external_ids_person_id ON person_external_ids USING btree (person_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE person_id_aliases (
                public_id text NOT NULL,
                person_id uuid NOT NULL,
                CONSTRAINT person_id_aliases_pkey PRIMARY KEY (public_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_person_id_aliases_person_id ON person_id_aliases USING btree (person_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE person_identifier_blocks (
                namespace text NOT NULL,
                external_id text NOT NULL,
                CONSTRAINT person_identifier_blocks_pkey PRIMARY KEY (namespace, external_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE person_identity_conflicts (
                claim_key text NOT NULL,
                claims jsonb NOT NULL,
                owners jsonb NOT NULL,
                source text NOT NULL,
                observed_at timestamptz DEFAULT CURRENT_TIMESTAMP NOT NULL,
                CONSTRAINT person_identity_conflicts_pkey PRIMARY KEY (claim_key)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE series_person_credit_state (
                series_id uuid NOT NULL,
                cast_initialized boolean DEFAULT false NOT NULL,
                crew_initialized boolean DEFAULT false NOT NULL,
                CONSTRAINT series_person_credit_state_pkey PRIMARY KEY (series_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE series_person_credits (
                id uuid NOT NULL,
                series_id uuid NOT NULL,
                person_id uuid NOT NULL,
                category text NOT NULL,
                role text NOT NULL,
                job text NOT NULL,
                character_name text,
                department text,
                credited_name text,
                billing_order integer,
                provider_credit_id text,
                credit_key text NOT NULL,
                CONSTRAINT series_person_credits_pkey PRIMARY KEY (id),
                CONSTRAINT chk_series_person_credits_category CHECK (category IN ('cast', 'crew'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_series_person_credits_person_id ON series_person_credits USING btree (person_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_series_person_credits_series_id_credit_key
                ON series_person_credits USING btree (series_id, credit_key)
            SQL);
    }

    private function createIntroAndOutroTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_intro_decisions (
                id uuid NOT NULL,
                link_id uuid NOT NULL,
                segment_type text NOT NULL,
                file_hash text NOT NULL,
                evidence_version text NOT NULL,
                source text NOT NULL,
                outcome text NOT NULL,
                start_ms integer,
                end_ms integer,
                CONSTRAINT catalog_intro_decisions_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_catalog_intro_decisions_link_id_segment_type UNIQUE (link_id, segment_type),
                CONSTRAINT chk_catalog_intro_decisions_evidence CHECK (file_hash <> '' AND evidence_version <> ''),
                CONSTRAINT chk_catalog_intro_decisions_interval CHECK (
                    (outcome = 'no_intro' AND start_ms IS NULL AND end_ms IS NULL)
                    OR (
                        outcome = 'interval' AND start_ms IS NOT NULL AND end_ms IS NOT NULL AND start_ms >= 0
                        AND end_ms > start_ms)),
                CONSTRAINT chk_catalog_intro_decisions_source CHECK (source IN ('manual', 'chapter', 'fingerprint')),
                CONSTRAINT chk_catalog_intro_decisions_type CHECK (segment_type = 'intro')
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_intro_runs (
                library_id uuid NOT NULL,
                season_id uuid NOT NULL,
                requested_generation bigint DEFAULT 1 NOT NULL,
                active_generation bigint DEFAULT 0 NOT NULL,
                completed_generation bigint DEFAULT 0 NOT NULL,
                lease_token uuid,
                lease_until timestamptz,
                due_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                scratch_bytes bigint DEFAULT 0 NOT NULL,
                progress jsonb DEFAULT '{}'::jsonb NOT NULL,
                CONSTRAINT catalog_intro_runs_pkey PRIMARY KEY (library_id, season_id),
                CONSTRAINT chk_catalog_intro_runs_generation CHECK (
                    requested_generation >= active_generation AND active_generation >= completed_generation
                    AND completed_generation >= 0),
                CONSTRAINT chk_catalog_intro_runs_lease CHECK ((lease_token IS NULL) = (lease_until IS NULL)),
                CONSTRAINT chk_catalog_intro_runs_progress CHECK (octet_length((progress)::text) <= 16777216),
                CONSTRAINT chk_catalog_intro_runs_scratch_bytes CHECK (scratch_bytes >= 0 AND scratch_bytes <= 268435456)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_catalog_intro_runs_due_at
                ON catalog_intro_runs USING btree (due_at) WHERE requested_generation > completed_generation
            SQL);
        $this->addSql('CREATE INDEX idx_catalog_intro_runs_season_id ON catalog_intro_runs USING btree (season_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_intro_windows (
                library_id uuid NOT NULL,
                season_id uuid NOT NULL,
                generation bigint NOT NULL,
                window_key text NOT NULL,
                words bytea NOT NULL,
                CONSTRAINT catalog_intro_windows_pkey PRIMARY KEY (library_id, season_id, generation, window_key),
                CONSTRAINT chk_catalog_intro_windows_key CHECK (window_key ~ '^[0-9a-f]{32}$'),
                CONSTRAINT chk_catalog_intro_windows_words CHECK (
                    octet_length(words) <= 6000 AND ((octet_length(words) % 4) = 0))
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_outro_decisions (
                link_id uuid NOT NULL,
                library_id uuid NOT NULL,
                season_id uuid NOT NULL,
                file_hash text NOT NULL,
                evidence_version text NOT NULL,
                source text NOT NULL,
                start_ms integer,
                evidence_hash text NOT NULL,
                generation bigint NOT NULL,
                CONSTRAINT catalog_outro_decisions_pkey PRIMARY KEY (link_id),
                CONSTRAINT chk_catalog_outro_decisions_boundary CHECK (start_ms IS NULL OR start_ms >= 0),
                CONSTRAINT chk_catalog_outro_decisions_evidence CHECK (
                    file_hash <> '' AND evidence_version <> '' AND evidence_hash ~ '^[0-9a-f]{16}$'),
                CONSTRAINT chk_catalog_outro_decisions_generation CHECK (generation > 0),
                CONSTRAINT chk_catalog_outro_decisions_source CHECK (source IN ('chapter', 'fingerprint'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_catalog_outro_decisions_library_id_season_id
                ON catalog_outro_decisions USING btree (library_id, season_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_outro_runs (
                library_id uuid NOT NULL,
                season_id uuid NOT NULL,
                requested_generation bigint DEFAULT 1 NOT NULL,
                active_generation bigint DEFAULT 0 NOT NULL,
                completed_generation bigint DEFAULT 0 NOT NULL,
                lease_token uuid,
                lease_until timestamptz,
                due_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                scratch_bytes bigint DEFAULT 0 NOT NULL,
                progress jsonb DEFAULT '{}'::jsonb NOT NULL,
                CONSTRAINT catalog_outro_runs_pkey PRIMARY KEY (library_id, season_id),
                CONSTRAINT chk_catalog_outro_runs_generation CHECK (
                    requested_generation >= active_generation AND active_generation >= completed_generation
                    AND completed_generation >= 0),
                CONSTRAINT chk_catalog_outro_runs_lease CHECK ((lease_token IS NULL) = (lease_until IS NULL)),
                CONSTRAINT chk_catalog_outro_runs_progress CHECK (octet_length((progress)::text) <= 16777216),
                CONSTRAINT chk_catalog_outro_runs_scratch_bytes CHECK (scratch_bytes >= 0 AND scratch_bytes <= 268435456)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_catalog_outro_runs_due_at
                ON catalog_outro_runs USING btree (due_at) WHERE requested_generation > completed_generation
            SQL);
        $this->addSql('CREATE INDEX idx_catalog_outro_runs_season_id ON catalog_outro_runs USING btree (season_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_outro_windows (
                library_id uuid NOT NULL,
                season_id uuid NOT NULL,
                generation bigint NOT NULL,
                window_key text NOT NULL,
                words bytea NOT NULL,
                CONSTRAINT catalog_outro_windows_pkey PRIMARY KEY (library_id, season_id, generation, window_key),
                CONSTRAINT chk_catalog_outro_windows_key CHECK (window_key ~ '^[0-9a-f]{32}$'),
                CONSTRAINT chk_catalog_outro_windows_words CHECK (
                    octet_length(words) <= 6000 AND ((octet_length(words) % 4) = 0))
            )
            SQL);
    }

    private function createActivityTables(): void
    {
        // Each love table's primary key leads with the item, so it also serves the item's foreign
        // key and a merge's statements; its index serves the member's foreign key and their newest
        // loves.
        $this->addSql(<<<'SQL'
            CREATE TABLE album_loves (
                album_id uuid NOT NULL,
                user_id uuid NOT NULL,
                loved_at timestamptz NOT NULL,
                CONSTRAINT album_loves_pkey PRIMARY KEY (album_id, user_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_album_loves_user_id_loved_at_album_id ON album_loves USING btree (user_id, loved_at, album_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE artist_loves (
                artist_id uuid NOT NULL,
                user_id uuid NOT NULL,
                loved_at timestamptz NOT NULL,
                CONSTRAINT artist_loves_pkey PRIMARY KEY (artist_id, user_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_artist_loves_user_id_loved_at_artist_id
                ON artist_loves USING btree (user_id, loved_at, artist_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE media_activities (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                activity_type text NOT NULL,
                song_id uuid,
                album_id uuid,
                artist_id uuid,
                movie_id uuid,
                play_count integer,
                last_played_at timestamptz,
                last_platform text,
                last_player text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT media_activities_pkey PRIMARY KEY (id),
                CONSTRAINT chk_media_activities_last_platform_length CHECK (char_length(last_platform) <= 64),
                CONSTRAINT chk_media_activities_last_player_length CHECK (char_length(last_player) <= 64)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_media_activities_activity_type_user_id ON media_activities USING btree (activity_type, user_id)');
        $this->addSql('CREATE INDEX idx_media_activities_album_id ON media_activities USING btree (album_id)');
        $this->addSql('CREATE INDEX idx_media_activities_artist_id ON media_activities USING btree (artist_id)');
        $this->addSql('CREATE INDEX idx_media_activities_movie_id ON media_activities USING btree (movie_id)');
        $this->addSql('CREATE INDEX idx_media_activities_public_id_trgm ON media_activities USING gin (public_id gin_trgm_ops)');
        $this->addSql('CREATE INDEX idx_media_activities_song_id ON media_activities USING btree (song_id)');
        $this->addSql('CREATE INDEX idx_media_activities_user_id ON media_activities USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_media_activities_public_id ON media_activities USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE member_series_audio_preferences (
                user_id uuid NOT NULL,
                series_id uuid NOT NULL,
                mode text NOT NULL,
                language text,
                channels integer,
                commentary boolean,
                version integer NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT member_series_audio_preferences_pkey PRIMARY KEY (user_id, series_id),
                CONSTRAINT chk_member_series_audio_preferences_mode CHECK (mode IN ('inherit', 'track')),
                CONSTRAINT chk_member_series_audio_preferences_selection CHECK (
                    (mode = 'inherit' AND language IS NULL AND channels IS NULL AND commentary IS NULL)
                    OR (
                        mode = 'track' AND language IS NOT NULL AND language ~ '^[a-z]{2,3}(-[a-zA-Z0-9]{2,8})*$'
                        AND channels IS NOT NULL AND channels > 0 AND commentary IS NOT NULL)),
                CONSTRAINT chk_member_series_audio_preferences_version CHECK (version > 0)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_member_series_audio_preferences_series_id
                ON member_series_audio_preferences USING btree (series_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE member_series_subtitle_preferences (
                user_id uuid NOT NULL,
                series_id uuid NOT NULL,
                mode text NOT NULL,
                language text,
                forced boolean,
                sdh boolean,
                title text,
                version integer NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT member_series_subtitle_preferences_pkey PRIMARY KEY (user_id, series_id),
                CONSTRAINT chk_member_series_subtitle_preferences_mode CHECK (mode IN ('inherit', 'off', 'track')),
                CONSTRAINT chk_member_series_subtitle_preferences_selection CHECK (
                    (mode IN ('inherit', 'off') AND language IS NULL AND forced IS NULL AND sdh IS NULL AND title IS NULL)
                    OR (
                        mode = 'track' AND language IS NOT NULL AND language ~ '^[a-z]{2,3}(-[a-zA-Z0-9]{2,8})*$'
                        AND forced IS NOT NULL AND sdh IS NOT NULL)),
                CONSTRAINT chk_member_series_subtitle_preferences_version CHECK (version > 0)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_member_series_subtitle_preferences_series_id
                ON member_series_subtitle_preferences USING btree (series_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE movie_loves (
                movie_id uuid NOT NULL,
                user_id uuid NOT NULL,
                loved_at timestamptz NOT NULL,
                CONSTRAINT movie_loves_pkey PRIMARY KEY (movie_id, user_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_movie_loves_user_id_loved_at_movie_id ON movie_loves USING btree (user_id, loved_at, movie_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE recommendation_jobs (
                id uuid NOT NULL,
                public_id text NOT NULL,
                is_full boolean NOT NULL,
                user_id uuid,
                status text NOT NULL,
                total_songs integer DEFAULT 0 NOT NULL,
                completed_songs integer DEFAULT 0 NOT NULL,
                current_strategy text DEFAULT '' NOT NULL,
                strategy_counts jsonb DEFAULT '{}'::jsonb NOT NULL,
                fail_reason text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                started_at timestamptz,
                completed_at timestamptz,
                metadata jsonb DEFAULT '{}'::jsonb NOT NULL,
                original_job_id uuid,
                CONSTRAINT recommendation_jobs_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_recommendation_jobs_original_job_id ON recommendation_jobs USING btree (original_job_id)');
        $this->addSql('CREATE INDEX idx_recommendation_jobs_status ON recommendation_jobs USING btree (status)');
        $this->addSql('CREATE INDEX idx_recommendation_jobs_user_id ON recommendation_jobs USING btree (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_recommendation_jobs_public_id ON recommendation_jobs USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE recommendations (
                id uuid NOT NULL,
                user_id uuid,
                name text DEFAULT 'default' NOT NULL,
                source_type text NOT NULL,
                source_id text NOT NULL,
                target_type text NOT NULL,
                target_id text NOT NULL,
                score double precision DEFAULT 0 NOT NULL,
                "position" integer,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                public_id text NOT NULL,
                origin text DEFAULT 'generator' NOT NULL,
                CONSTRAINT recommendations_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_recommendations_public_id UNIQUE (public_id),
                CONSTRAINT chk_recommendations_name_length CHECK (char_length(name) <= 255),
                CONSTRAINT chk_recommendations_origin CHECK (origin IN ('generator', 'member'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_recommendations_target_type_target_id ON recommendations USING btree (target_type, target_id)');
        $this->addSql('CREATE INDEX idx_recommendations_user_id ON recommendations USING btree (user_id)');
        // The per-user count of member rows reads only those, however many rows a run for that user
        // generated.
        $this->addSql("CREATE INDEX idx_recommendations_user_id_member ON recommendations USING btree (user_id) WHERE origin = 'member'");
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_recommendations_source_target_name_user_id
                ON recommendations USING btree (
                    source_type, source_id, target_type, target_id, name, user_id) NULLS NOT DISTINCT
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE resume_positions (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                video_id uuid NOT NULL,
                position_seconds double precision,
                reported_at timestamptz NOT NULL,
                last_played_at timestamptz,
                protected_through_at timestamptz,
                origin_placement_id uuid,
                origin_episode_id uuid,
                origin_movie_id uuid,
                CONSTRAINT resume_positions_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_resume_positions_user_id_video_id UNIQUE (user_id, video_id),
                CONSTRAINT chk_resume_positions_origin_target CHECK (origin_episode_id IS NULL OR origin_movie_id IS NULL),
                CONSTRAINT chk_resume_positions_position CHECK (
                    (position_seconds >= (0)::double precision) AND (position_seconds < 'Infinity'::double precision)),
                CONSTRAINT chk_resume_positions_protected_time CHECK (
                    protected_through_at IS NULL OR protected_through_at <= reported_at)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_resume_positions_origin_episode_id ON resume_positions USING btree (origin_episode_id)');
        $this->addSql('CREATE INDEX idx_resume_positions_origin_movie_id ON resume_positions USING btree (origin_movie_id)');
        $this->addSql('CREATE INDEX idx_resume_positions_origin_placement_id ON resume_positions USING btree (origin_placement_id)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_resume_positions_user_id_last_played_at_video_id
                ON resume_positions USING btree (user_id, last_played_at, video_id)
                WHERE (position_seconds > (0)::double precision) AND origin_placement_id IS NOT NULL
                AND last_played_at IS NOT NULL
            SQL);
        $this->addSql('CREATE INDEX idx_resume_positions_video_id ON resume_positions USING btree (video_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE series_viewing_progress (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                series_id uuid NOT NULL,
                last_played_at timestamptz NOT NULL,
                completed_episode_id uuid,
                completed_at timestamptz,
                CONSTRAINT series_viewing_progress_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_series_viewing_progress_user_id_series_id UNIQUE (user_id, series_id),
                CONSTRAINT chk_series_viewing_progress_completion_time CHECK (
                    completed_at IS NULL OR completed_at <= last_played_at)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_series_viewing_progress_completed_episode_id
                ON series_viewing_progress USING btree (completed_episode_id)
            SQL);
        $this->addSql('CREATE INDEX idx_series_viewing_progress_series_id ON series_viewing_progress USING btree (series_id)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_series_viewing_progress_user_id_last_played_at
                ON series_viewing_progress USING btree (user_id, last_played_at)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE song_loves (
                song_id uuid NOT NULL,
                user_id uuid NOT NULL,
                loved_at timestamptz NOT NULL,
                CONSTRAINT song_loves_pkey PRIMARY KEY (song_id, user_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_song_loves_user_id_loved_at_song_id ON song_loves USING btree (user_id, loved_at, song_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE watched_mark_moves (
                operation_id uuid NOT NULL,
                CONSTRAINT watched_mark_moves_pkey PRIMARY KEY (operation_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE watched_marks (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                episode_id uuid,
                movie_id uuid,
                watched_at timestamptz NOT NULL,
                CONSTRAINT watched_marks_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_watched_marks_user_id_episode_id UNIQUE (user_id, episode_id),
                CONSTRAINT uniq_watched_marks_user_id_movie_id UNIQUE (user_id, movie_id),
                CONSTRAINT chk_watched_marks_single_target CHECK ((episode_id IS NOT NULL) <> (movie_id IS NOT NULL))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_watched_marks_episode_id ON watched_marks USING btree (episode_id)');
        $this->addSql('CREATE INDEX idx_watched_marks_movie_id ON watched_marks USING btree (movie_id)');
    }

    private function createPlaybackTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE audio_rendition_runtime (
                rendition_key text NOT NULL,
                track_key text NOT NULL,
                source_signature text NOT NULL,
                source_path text NOT NULL,
                format text NOT NULL,
                bitrate integer,
                output_directory text NOT NULL,
                state text NOT NULL,
                generation integer NOT NULL,
                partial_path text,
                final_path text,
                error text,
                worker_namespace text,
                worker_boot_id text,
                worker_id text,
                worker_launch_generation integer,
                worker_lease_epoch integer,
                claim_token text,
                lease_expires_at timestamptz,
                updated_at timestamptz NOT NULL,
                mode text DEFAULT 'encode' NOT NULL,
                stream_index integer,
                output_container text,
                source_hash text,
                failed_aac_implementation text,
                failure_retryable boolean DEFAULT false NOT NULL,
                CONSTRAINT audio_rendition_runtime_pkey PRIMARY KEY (rendition_key),
                CONSTRAINT chk_audio_rendition_operation CHECK (
                    (mode = 'encode' AND bitrate IS NOT NULL AND bitrate > 0)
                    OR (
                        mode = 'copy' AND bitrate IS NULL AND stream_index IS NOT NULL AND stream_index >= 0
                        AND output_container IS NOT NULL AND output_container = 'mp4' AND source_hash IS NOT NULL
                        AND source_hash <> '')),
                CONSTRAINT chk_audio_rendition_runtime_failed_aac_implementation CHECK (
                    failed_aac_implementation IS NULL
                    OR (state = 'failed' AND failed_aac_implementation IN ('bac', 'fdk_aac', 'ffmpeg'))),
                CONSTRAINT chk_audio_rendition_runtime_failure_retryable CHECK (
                    (NOT failure_retryable) OR (state = 'failed' AND failed_aac_implementation IS NULL)),
                CONSTRAINT chk_audio_rendition_state CHECK (
                    state IN ('pending', 'running', 'complete', 'failed') AND generation >= 0),
                CONSTRAINT chk_audio_rendition_stream_index CHECK (stream_index IS NULL OR stream_index >= 0),
                CONSTRAINT chk_audio_runtime_owner CHECK (
                    (
                        claim_token IS NULL AND lease_expires_at IS NULL AND worker_namespace IS NULL
                        AND worker_boot_id IS NULL AND worker_id IS NULL AND worker_launch_generation IS NULL
                        AND worker_lease_epoch IS NULL)
                    OR (
                        claim_token IS NOT NULL AND lease_expires_at IS NOT NULL AND worker_namespace IS NOT NULL
                        AND worker_boot_id IS NOT NULL AND worker_id IS NOT NULL AND worker_launch_generation IS NOT NULL
                        AND worker_launch_generation > 0 AND worker_lease_epoch IS NOT NULL AND worker_lease_epoch > 0))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_audio_rendition_runtime_pending
                ON audio_rendition_runtime USING btree (updated_at, rendition_key) WHERE state IN ('pending', 'running')
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE disc_menu_sessions (
                id uuid NOT NULL,
                owner_user_id uuid NOT NULL,
                video_id uuid NOT NULL,
                video_public_id text NOT NULL,
                status text NOT NULL,
                revision integer NOT NULL,
                state jsonb NOT NULL,
                inputs jsonb NOT NULL,
                last_input_sequence integer NOT NULL,
                forwarded_input_sequence integer NOT NULL,
                claim_token text,
                lease_expires_at timestamptz,
                client_read_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                client_id uuid NOT NULL,
                idle_since timestamptz NOT NULL,
                CONSTRAINT disc_menu_sessions_pkey PRIMARY KEY (id),
                CONSTRAINT chk_disc_menu_sessions_claim CHECK ((claim_token IS NULL) = (lease_expires_at IS NULL)),
                CONSTRAINT chk_disc_menu_sessions_counters CHECK (
                    revision >= 0 AND last_input_sequence >= 0 AND forwarded_input_sequence >= 0),
                CONSTRAINT chk_disc_menu_sessions_inputs CHECK (jsonb_typeof(inputs) = 'array'),
                CONSTRAINT chk_disc_menu_sessions_status CHECK (
                    status IN ('preparing', 'menu', 'content', 'failed', 'closed'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_disc_menu_sessions_created_at_id
                ON disc_menu_sessions USING btree (created_at, id) WHERE status = 'preparing'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_disc_menu_sessions_created_at_id_final
                ON disc_menu_sessions USING btree (created_at, id) WHERE status IN ('failed', 'closed')
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_disc_menu_sessions_owner_user_id_status
                ON disc_menu_sessions USING btree (owner_user_id, status)
            SQL);
        $this->addSql('CREATE INDEX idx_disc_menu_sessions_video_id ON disc_menu_sessions USING btree (video_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_disc_menu_sessions_owner_user_id_client_id
                ON disc_menu_sessions USING btree (owner_user_id, client_id)
                WHERE status IN ('preparing', 'menu', 'content')
            SQL);

        // The jsonb bounds here and on the other tables measure the value's text form, whose length
        // depends on the value alone. pg_column_size() reads a stored value's compressed size and a
        // new value's raw size, so a stored value could pass and still fail every rewrite.
        $this->addSql(<<<'SQL'
            CREATE TABLE listening_sessions (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                active_device_id uuid,
                queue jsonb DEFAULT '[]'::jsonb NOT NULL,
                current_track_index integer DEFAULT 0 NOT NULL,
                "position" double precision DEFAULT 0 NOT NULL,
                playback_state text DEFAULT 'stopped' NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                last_used_at timestamptz,
                public_id text NOT NULL,
                revision integer DEFAULT 0 NOT NULL,
                media jsonb,
                desired_state text DEFAULT 'stopped' NOT NULL,
                observed_state text DEFAULT 'unknown' NOT NULL,
                selected_destination_id uuid,
                active_incarnation_id uuid,
                viewing_generation uuid,
                previous_viewing_generation uuid,
                autoplay_cancelled boolean DEFAULT false NOT NULL,
                CONSTRAINT listening_sessions_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_listening_sessions_id_user_id UNIQUE (id, user_id),
                CONSTRAINT uniq_listening_sessions_public_id UNIQUE (public_id),
                CONSTRAINT chk_listening_sessions_queue_size CHECK (octet_length((queue)::text) <= 262144),
                CONSTRAINT listening_sessions_desired_state_check CHECK (desired_state IN ('playing', 'paused', 'stopped')),
                CONSTRAINT listening_sessions_observed_state_check CHECK (
                    observed_state IN ('playing', 'paused', 'stopped', 'unknown')),
                CONSTRAINT listening_sessions_revision_check CHECK (revision >= 0)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_listening_sessions_active_incarnation_id_user_id
                ON listening_sessions USING btree (active_incarnation_id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_listening_sessions_selected_destination_id_user_id
                ON listening_sessions USING btree (selected_destination_id, user_id)
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_listening_sessions_user_id ON listening_sessions USING btree (user_id)');

        // One row per running child, rewritten by its media worker whenever its children change.
        // The key is a job ID, an audio runtime key or a disc menu session ID, so one text column
        // holds all of them; audio keys are not UUIDs. No foreign keys: job cleanup deletes runtime
        // rows while their child may still run. Logged, not UNLOGGED: crash recovery would empty an
        // unlogged table under children that still hold their slots. The generations are bigint
        // because the worker's launch identity and native client generations run to PHP_INT_MAX.
        $this->addSql(<<<'SQL'
            CREATE TABLE media_slot_holders (
                namespace text NOT NULL,
                boot_id text NOT NULL,
                worker_id text NOT NULL,
                launch_generation bigint NOT NULL,
                lease_epoch bigint NOT NULL,
                holder_kind text NOT NULL,
                holder_key text NOT NULL,
                session_id uuid,
                client_id text,
                client_generation bigint,
                launched_at timestamptz NOT NULL,
                CONSTRAINT media_slot_holders_pkey PRIMARY KEY (
                    namespace, boot_id, launch_generation, holder_kind, holder_key),
                CONSTRAINT chk_media_slot_holders_holder_kind CHECK (
                    holder_kind IN ('video', 'audio', 'disc-menu', 'download'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_media_slot_holders_namespace_client_id
                ON media_slot_holders USING btree (namespace, client_id) WHERE client_id IS NOT NULL
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE playback_commands (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                attempt_id uuid NOT NULL,
                request_id uuid NOT NULL,
                request_digest text NOT NULL,
                incarnation_id uuid,
                epoch integer,
                revision integer NOT NULL,
                type text NOT NULL,
                payload jsonb NOT NULL,
                outcome text,
                acknowledged_at timestamptz,
                expires_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL,
                rejection_reason text,
                disclosed_at timestamptz,
                settled_revision integer,
                CONSTRAINT playback_commands_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_playback_commands_request_replay UNIQUE (
                    session_id, request_id, type, incarnation_id, revision),
                CONSTRAINT chk_playback_commands_authority CHECK (
                    (
                        incarnation_id IS NULL AND epoch IS NULL AND outcome IS NOT NULL AND outcome = 'retained'
                        AND acknowledged_at IS NOT NULL AND type IN ('load', 'play', 'pause', 'seek', 'stop', 'queue'))
                    OR (incarnation_id IS NOT NULL AND epoch IS NOT NULL AND epoch > 0)),
                CONSTRAINT chk_playback_commands_rejection_reason CHECK (
                    rejection_reason IS NULL
                    OR (
                        outcome IS NOT NULL AND outcome = 'rejected'
                        AND rejection_reason IN (
                            'source_color_metadata_unavailable', 'video_pixel_format_unsupported',
                            'video_bit_depth_unsupported', 'video_hdr_unsupported', 'subtitle_burn_in_required',
                            'video_codec_unsupported', 'video_dimensions_unsupported', 'audio_codec_unsupported',
                            'audio_channels_unsupported', 'source_stream_metadata_unavailable',
                            'audio_stream_selection_requires_remux', 'container_unsupported', 'audio_stream_unavailable',
                            'audio_transcoding_disabled', 'destination_media_unsupported', 'subtitle_delivery_unsupported',
                            'browser_rejected_source', 'media_unavailable', 'unknown', 'subtitle_unavailable',
                            'subtitle_selection_required', 'declined_at_destination', 'destination_busy'))),
                CONSTRAINT chk_playback_commands_settled_revision CHECK (
                    (settled_revision IS NULL AND outcome IS DISTINCT FROM 'never_effective')
                    OR (
                        settled_revision IS NOT NULL AND settled_revision >= revision
                        AND (NOT (outcome IS DISTINCT FROM 'never_effective')))),
                CONSTRAINT playback_commands_type_check CHECK (
                    type IN (
                        'prepare', 'quiesce', 'start', 'stop', 'play', 'pause', 'seek', 'load', 'observe', 'volume',
                        'queue', 'advance', 'subtitle'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_playback_commands_incarnation_id_user_id
                ON playback_commands USING btree (incarnation_id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_playback_commands_pending_controls
                ON playback_commands USING btree (session_id, created_at)
                WHERE acknowledged_at IS NULL
                AND type IN ('play', 'pause', 'seek', 'load', 'stop', 'volume', 'queue', 'advance', 'subtitle')
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_playback_commands_replay
                ON playback_commands USING btree (incarnation_id, created_at) WHERE acknowledged_at IS NULL
            SQL);
        $this->addSql('CREATE INDEX idx_playback_commands_session_id_user_id ON playback_commands USING btree (session_id, user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE playback_destination_incarnations (
                id uuid NOT NULL,
                destination_id uuid NOT NULL,
                user_id uuid NOT NULL,
                epoch integer NOT NULL,
                capability_hash text NOT NULL,
                expires_at timestamptz NOT NULL,
                retired_at timestamptz,
                observed_volume double precision,
                observed_state text DEFAULT 'unknown' NOT NULL,
                "position" double precision DEFAULT 0 NOT NULL,
                tab_id uuid,
                local_recovery_eligible boolean DEFAULT false NOT NULL,
                recovery_credential_hash text,
                recovery_expires_at timestamptz,
                recovery_revoked_at timestamptz,
                recovery_result jsonb,
                page_id uuid,
                CONSTRAINT playback_destination_incarnations_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_playback_destination_incarnations_destination_id_epoch UNIQUE (destination_id, epoch),
                CONSTRAINT uniq_playback_destination_incarnations_id_user_id UNIQUE (id, user_id),
                CONSTRAINT chk_playback_destination_incarnations_local_recovery_authority CHECK (
                    (
                        (NOT local_recovery_eligible) AND tab_id IS NULL AND recovery_credential_hash IS NULL
                        AND recovery_expires_at IS NULL AND recovery_revoked_at IS NULL AND recovery_result IS NULL)
                    OR (
                        local_recovery_eligible AND tab_id IS NOT NULL AND recovery_credential_hash IS NOT NULL
                        AND recovery_credential_hash ~ '^[0-9a-f]{64}$' AND recovery_expires_at IS NOT NULL)),
                CONSTRAINT playback_destination_incarnations_epoch_check CHECK (epoch > 0),
                CONSTRAINT playback_destination_incarnations_observed_volume_check CHECK (
                    (observed_volume >= (0)::double precision) AND (observed_volume <= (1)::double precision)),
                CONSTRAINT playback_destination_incarnations_position_check CHECK ("position" >= (0)::double precision)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_playback_destination_incarnations_destination_id_user_id
                ON playback_destination_incarnations USING btree (destination_id, user_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE playback_destinations (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                device_id uuid NOT NULL,
                endpoint_id uuid,
                name text NOT NULL,
                kind text DEFAULT 'browser' NOT NULL,
                capabilities jsonb DEFAULT '["song", "video"]'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT playback_destinations_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_playback_destinations_id_user_id UNIQUE (id, user_id),
                CONSTRAINT uniq_playback_destinations_public_id UNIQUE (public_id),
                CONSTRAINT uniq_playback_destinations_user_id_device_id_endpoint_id UNIQUE (user_id, device_id, endpoint_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE playback_transfers (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                request_id uuid NOT NULL,
                request_digest text NOT NULL,
                source_incarnation_id uuid,
                target_incarnation_id uuid NOT NULL,
                state text NOT NULL,
                desired_state text NOT NULL,
                "position" double precision NOT NULL,
                revision integer NOT NULL,
                expires_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT playback_transfers_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_playback_transfers_id_user_id UNIQUE (id, user_id),
                CONSTRAINT uniq_playback_transfers_session_id_request_id UNIQUE (session_id, request_id),
                CONSTRAINT playback_transfers_desired_state_check CHECK (desired_state IN ('playing', 'paused', 'stopped')),
                CONSTRAINT playback_transfers_position_check CHECK ("position" >= (0)::double precision),
                CONSTRAINT playback_transfers_state_check CHECK (
                    state IN ('preparing', 'quiescing', 'starting', 'committed', 'uncertain', 'failed'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_playback_transfers_session_id_user_id ON playback_transfers USING btree (session_id, user_id)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_playback_transfers_source_incarnation_id_user_id
                ON playback_transfers USING btree (source_incarnation_id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_playback_transfers_target_incarnation_id_user_id
                ON playback_transfers USING btree (target_incarnation_id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_playback_transfers_current
                ON playback_transfers USING btree (session_id) WHERE state NOT IN ('committed', 'failed')
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE transcode_control_receipts (
                session_id uuid NOT NULL,
                request_id text NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT transcode_control_receipts_pkey PRIMARY KEY (session_id, request_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE transcode_jobs (
                id uuid NOT NULL,
                public_id text NOT NULL,
                video_id uuid NOT NULL,
                quality_tier_name text NOT NULL,
                status text DEFAULT 'pending' NOT NULL,
                reference_count integer DEFAULT 0 NOT NULL,
                total_segments integer DEFAULT 0 NOT NULL,
                completed_segments integer DEFAULT 0 NOT NULL,
                output_directory text DEFAULT '' NOT NULL,
                init_segment_path text,
                segment_map jsonb DEFAULT '{}'::jsonb NOT NULL,
                probe_data jsonb DEFAULT '{}'::jsonb NOT NULL,
                video_codec text,
                audio_codec text,
                video_bitrate integer DEFAULT 0 NOT NULL,
                audio_bitrate integer DEFAULT 0 NOT NULL,
                width integer DEFAULT 0 NOT NULL,
                height integer DEFAULT 0 NOT NULL,
                framerate double precision DEFAULT 0 NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                fail_reason text,
                measured_loudness jsonb DEFAULT '{}'::jsonb NOT NULL,
                audio_track_languages jsonb DEFAULT '[]'::jsonb NOT NULL,
                audio_segment_map jsonb DEFAULT '{}'::jsonb NOT NULL,
                owner_user_id uuid,
                presentation_selection jsonb,
                presentation_key text DEFAULT 'legacy' NOT NULL,
                request_id text NOT NULL,
                party_id uuid,
                party_item_id uuid,
                CONSTRAINT transcode_jobs_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_transcode_jobs_party_id ON transcode_jobs USING btree (party_id)');
        $this->addSql('CREATE INDEX idx_transcode_jobs_party_item_id ON transcode_jobs USING btree (party_item_id)');
        $this->addSql('CREATE INDEX idx_transcode_jobs_status ON transcode_jobs USING btree (status)');
        $this->addSql('CREATE INDEX idx_transcode_jobs_video_id ON transcode_jobs USING btree (video_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_transcode_jobs_owner_user_id_video_id_quality_tier_name
                ON transcode_jobs USING btree (owner_user_id, video_id, quality_tier_name, presentation_key, request_id)
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_transcode_jobs_public_id ON transcode_jobs USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE transcode_runtime_state (
                job_id uuid NOT NULL,
                session_id uuid NOT NULL,
                request_id text NOT NULL,
                desired jsonb NOT NULL,
                desired_revision integer NOT NULL,
                observed_revision integer NOT NULL,
                generation integer NOT NULL,
                outcome text NOT NULL,
                output_directory text,
                error text,
                admission_deadline timestamptz NOT NULL,
                worker_namespace text,
                worker_boot_id text,
                worker_id text,
                worker_launch_generation integer,
                worker_lease_epoch integer,
                claim_token text,
                lease_expires_at timestamptz,
                updated_at timestamptz NOT NULL,
                CONSTRAINT transcode_runtime_state_pkey PRIMARY KEY (job_id),
                CONSTRAINT chk_transcode_runtime_outcome CHECK (
                    outcome IN ('pending', 'accepted', 'ready', 'complete', 'failed', 'cancelled', 'refused')),
                CONSTRAINT chk_transcode_runtime_owner CHECK (
                    (
                        claim_token IS NULL AND lease_expires_at IS NULL AND worker_namespace IS NULL
                        AND worker_boot_id IS NULL AND worker_id IS NULL AND worker_launch_generation IS NULL
                        AND worker_lease_epoch IS NULL)
                    OR (
                        claim_token IS NOT NULL AND lease_expires_at IS NOT NULL AND worker_namespace IS NOT NULL
                        AND worker_boot_id IS NOT NULL AND worker_id IS NOT NULL AND worker_launch_generation IS NOT NULL
                        AND worker_launch_generation > 0 AND worker_lease_epoch IS NOT NULL AND worker_lease_epoch > 0)),
                CONSTRAINT chk_transcode_runtime_revision CHECK (
                    desired_revision > 0 AND observed_revision >= 0 AND observed_revision <= desired_revision
                    AND generation > 0)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_transcode_runtime_state_pending
                ON transcode_runtime_state USING btree (updated_at, job_id)
                WHERE outcome IN ('pending', 'accepted', 'ready')
            SQL);
        $this->addSql('CREATE INDEX idx_transcode_runtime_state_session_id ON transcode_runtime_state USING btree (session_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE transcode_sessions (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                job_id uuid NOT NULL,
                video_id uuid NOT NULL,
                state text DEFAULT 'pending' NOT NULL,
                priority text DEFAULT 'normal' NOT NULL,
                audio_profile jsonb DEFAULT '{}'::jsonb NOT NULL,
                current_segment_index integer DEFAULT 0 NOT NULL,
                wall_clock_offset double precision DEFAULT 0 NOT NULL,
                metrics jsonb DEFAULT '{}'::jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                party_id uuid,
                party_item_id uuid,
                CONSTRAINT transcode_sessions_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_transcode_sessions_job_id ON transcode_sessions USING btree (job_id)');
        $this->addSql('CREATE INDEX idx_transcode_sessions_party_id ON transcode_sessions USING btree (party_id)');
        $this->addSql('CREATE INDEX idx_transcode_sessions_party_item_id ON transcode_sessions USING btree (party_item_id)');
        $this->addSql('CREATE INDEX idx_transcode_sessions_state ON transcode_sessions USING btree (state)');
        $this->addSql('CREATE INDEX idx_transcode_sessions_user_id ON transcode_sessions USING btree (user_id)');
        $this->addSql('CREATE INDEX idx_transcode_sessions_video_id ON transcode_sessions USING btree (video_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_transcode_sessions_public_id ON transcode_sessions USING btree (public_id)');
    }

    private function createDownloadTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE download_estimates (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                cache_key text NOT NULL,
                state text NOT NULL,
                reason text,
                result jsonb,
                generation integer NOT NULL,
                lease_holder text,
                lease_expires_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                video_id uuid NOT NULL,
                sample_key text NOT NULL,
                request jsonb NOT NULL,
                progress_percent integer NOT NULL,
                lapsed_leases integer DEFAULT 0 NOT NULL,
                CONSTRAINT download_estimates_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_download_estimates_public_id UNIQUE (public_id),
                CONSTRAINT uniq_download_estimates_user_id_cache_key UNIQUE (user_id, cache_key),
                CONSTRAINT chk_download_estimates_state CHECK (
                    state IN ('queued', 'running', 'ready', 'failed', 'cancelled'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_download_estimates_sample_key_updated_at
                ON download_estimates USING btree (sample_key, updated_at) WHERE state = 'ready'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_download_estimates_state_created_at_id
                ON download_estimates USING btree (state, created_at, id) WHERE state IN ('queued', 'running')
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_download_estimates_updated_at
                ON download_estimates USING btree (updated_at) WHERE state IN ('ready', 'failed', 'cancelled')
            SQL);
        $this->addSql('CREATE INDEX idx_download_estimates_video_id ON download_estimates USING btree (video_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE download_presets (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                device_public_id text NOT NULL,
                name text NOT NULL,
                choices jsonb NOT NULL,
                is_default boolean NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT download_presets_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_download_presets_public_id UNIQUE (public_id),
                CONSTRAINT uniq_download_presets_user_id_device_public_id_name UNIQUE (user_id, device_public_id, name)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_download_presets_user_id_device_public_id
                ON download_presets USING btree (user_id, device_public_id) WHERE is_default
            SQL);

        // A download keeps its row after it ends, so the table outgrows the downloads that each
        // partial index serves.
        $this->addSql(<<<'SQL'
            CREATE TABLE offline_downloads (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                device_public_id text NOT NULL,
                video_id uuid,
                state text NOT NULL,
                stage text,
                reason text,
                progress_percent integer NOT NULL,
                selection jsonb NOT NULL,
                encoder_pin jsonb,
                source_pin jsonb NOT NULL,
                request_id text NOT NULL,
                generation integer NOT NULL,
                lease_holder text,
                lease_expires_at timestamptz,
                transfer_generation integer NOT NULL,
                reserved_bytes bigint NOT NULL,
                file_bytes bigint,
                sha256 text,
                queued_at timestamptz NOT NULL,
                ready_at timestamptz,
                fetched_at timestamptz,
                purge_after timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                estimate jsonb,
                device_capabilities jsonb NOT NULL,
                lapsed_leases integer DEFAULT 0 NOT NULL,
                CONSTRAINT offline_downloads_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_offline_downloads_public_id UNIQUE (public_id),
                CONSTRAINT uniq_offline_downloads_user_id_request_id UNIQUE (user_id, request_id),
                CONSTRAINT chk_offline_downloads_state CHECK (
                    state IN (
                        'queued', 'preparing', 'paused', 'ready', 'fetched', 'expired', 'failed', 'cancelled', 'released'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_offline_downloads_device_public_id_user_id
                ON offline_downloads USING btree (device_public_id, user_id)
            SQL);
        // The media worker's admission reads preparing downloads whose lease lapsed beside the
        // queue.
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_offline_downloads_lease_expires_at
                ON offline_downloads USING btree (lease_expires_at) WHERE state = 'preparing'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_offline_downloads_purge_after
                ON offline_downloads USING btree (purge_after) WHERE state = 'fetched'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_offline_downloads_queued_at_id
                ON offline_downloads USING btree (queued_at, id) WHERE state = 'queued' AND reason = 'storage'
            SQL);
        $this->addSql("CREATE INDEX idx_offline_downloads_ready_at ON offline_downloads USING btree (ready_at) WHERE state = 'ready'");
        // The global queue: the rows waiting for a slot, oldest first.
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_offline_downloads_state_queued_at_id
                ON offline_downloads USING btree (state, queued_at, id) WHERE state IN ('queued', 'paused')
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_offline_downloads_state_reason_reserved_bytes_file_bytes
                ON offline_downloads USING btree (state, reason, reserved_bytes, file_bytes)
                WHERE (selection ->> 'original') = 'false'
                AND state IN ('queued', 'preparing', 'paused', 'ready', 'fetched')
            SQL);
        $this->addSql('CREATE INDEX idx_offline_downloads_video_id ON offline_downloads USING btree (video_id)');
    }

    private function createRadioTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE country_subscriptions (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                source_id uuid NOT NULL,
                country_code text NOT NULL,
                last_synced_at timestamptz,
                created_at timestamptz NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT country_subscriptions_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_country_subscriptions_public_id UNIQUE (public_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_country_subscriptions_source_id ON country_subscriptions USING btree (source_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_country_subscriptions_user_id_source_id_country_code
                ON country_subscriptions USING btree (user_id, source_id, country_code)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE radio_sessions (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                active_station_id uuid,
                active_stream_url text,
                state text DEFAULT 'stopped' NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT radio_sessions_pkey PRIMARY KEY (id),
                CONSTRAINT chk_radio_sessions_active_stream_url_length CHECK (char_length(active_stream_url) <= 2048)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_radio_sessions_active_station_id ON radio_sessions USING btree (active_station_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_radio_sessions_user_id ON radio_sessions USING btree (user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE radio_sources (
                id uuid NOT NULL,
                name text NOT NULL,
                type text NOT NULL,
                sync_url text NOT NULL,
                sync_config jsonb DEFAULT '{}'::jsonb NOT NULL,
                sync_schedule text,
                is_active boolean DEFAULT true NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT radio_sources_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_radio_sources_public_id UNIQUE (public_id)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE radio_stations (
                id uuid NOT NULL,
                source_id uuid NOT NULL,
                external_id text NOT NULL,
                name text NOT NULL,
                country text NOT NULL,
                language text,
                genres jsonb DEFAULT '[]'::jsonb NOT NULL,
                tags jsonb DEFAULT '[]'::jsonb NOT NULL,
                streams jsonb DEFAULT '[]'::jsonb NOT NULL,
                logo text,
                website text,
                last_checked_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                public_id text NOT NULL,
                CONSTRAINT radio_stations_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_radio_stations_public_id UNIQUE (public_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_radio_stations_country ON radio_stations USING btree (country)');
        $this->addSql('CREATE INDEX idx_radio_stations_source_id_country ON radio_stations USING btree (source_id, country)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_radio_stations_source_id_external_id
                ON radio_stations USING btree (source_id, external_id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE starred_stations (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                station_id uuid NOT NULL,
                starred_at timestamptz NOT NULL,
                CONSTRAINT starred_stations_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_starred_stations_station_id ON starred_stations USING btree (station_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_starred_stations_user_id_station_id
                ON starred_stations USING btree (user_id, station_id)
            SQL);
    }

    private function createPartyTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE party_bars (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                source text NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT party_bars_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_bars_source CHECK (
                    source IN ('declined_by_host', 'removed_by_host', 'removed_by_administrator'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_bars_session_id ON party_bars USING btree (session_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_bars_user_id_session_id ON party_bars USING btree (user_id, session_id)');

        // One row per accepted command: a command sent again with its request ID answers with the
        // revision it produced and changes nothing.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_command_receipts (
                session_id uuid NOT NULL,
                request_id uuid NOT NULL,
                revision bigint NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT party_command_receipts_pkey PRIMARY KEY (session_id, request_id),
                CONSTRAINT chk_party_command_receipts_revision CHECK (revision >= 0)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE party_events (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                action text NOT NULL,
                "position" double precision,
                occurred_at timestamptz NOT NULL,
                CONSTRAINT party_events_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_events_occurred_at ON party_events USING btree (occurred_at)');
        $this->addSql('CREATE INDEX idx_party_events_session_id ON party_events USING btree (session_id)');
        $this->addSql('CREATE INDEX idx_party_events_user_id ON party_events USING btree (user_id)');

        // One row per invited user and party, inserted and deleted but never updated.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_invitations (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT party_invitations_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_invitations_session_id ON party_invitations USING btree (session_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_party_invitations_user_id_session_id
                ON party_invitations USING btree (user_id, session_id)
            SQL);

        // An item whose media is deleted stays, without its reference, as unavailable; the check
        // lets only the reference of the item's own media kind be set. Members who cannot see an
        // item's library, and the recap after its media or its adder's account is deleted, show the
        // stored title, subtitle, artwork and adder's name.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_items (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                "position" integer NOT NULL,
                media_kind text NOT NULL,
                video_id uuid,
                song_id uuid,
                state text NOT NULL,
                added_by uuid,
                added_at timestamptz NOT NULL,
                public_id text NOT NULL,
                title text NOT NULL,
                subtitle text,
                artwork text,
                added_by_name text,
                CONSTRAINT party_items_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_items_media CHECK (
                    (media_kind = 'video' AND song_id IS NULL) OR (media_kind = 'song' AND video_id IS NULL)),
                CONSTRAINT chk_party_items_state CHECK (state IN ('queued', 'played', 'skipped'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_items_added_by ON party_items USING btree (added_by)');
        $this->addSql('CREATE INDEX idx_party_items_session_id_position ON party_items USING btree (session_id, "position")');
        $this->addSql('CREATE INDEX idx_party_items_song_id ON party_items USING btree (song_id)');
        $this->addSql('CREATE INDEX idx_party_items_video_id ON party_items USING btree (video_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_items_public_id ON party_items USING btree (public_id)');

        // A join request exists only while it is pending, so one per user and party is one pending
        // request.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_join_requests (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT party_join_requests_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_join_requests_session_id ON party_join_requests USING btree (session_id)');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_party_join_requests_user_id_session_id
                ON party_join_requests USING btree (user_id, session_id)
            SQL);

        // One row per user and party: leaving keeps it as the record of having taken part, and
        // joining again resumes it.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_participants (
                id uuid NOT NULL,
                public_id text NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                joined_at timestamptz NOT NULL,
                left_at timestamptz,
                left_reason text,
                member_state text NOT NULL,
                follow_device text,
                lease_expires_at timestamptz,
                audio_profile_id text,
                subtitle_track_id text,
                updated_at timestamptz NOT NULL,
                sync_health text,
                item_loaded boolean NOT NULL,
                hold_used boolean NOT NULL,
                reported_position double precision,
                reported_drift double precision,
                CONSTRAINT party_participants_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_participants_left CHECK (
                    ((left_at IS NULL) = (left_reason IS NULL))
                    AND left_reason IN (
                        'left', 'removed', 'removed_by_administrator', 'access_ended', 'account_deleted', 'party_ended')),
                CONSTRAINT chk_party_participants_member_state CHECK (member_state IN ('following', 'stepped_out', 'away')),
                CONSTRAINT chk_party_participants_sync_health CHECK (
                    sync_health IN ('in_sync', 'catching_up', 'buffering', 'no_stream'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_participants_session_id ON party_participants USING btree (session_id)');
        // A user takes part live in at most one party at a time, across all parties.
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_party_participants_live
                ON party_participants USING btree (user_id) WHERE left_at IS NULL
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_party_participants_public_id ON party_participants USING btree (public_id)');
        // Leads with the user, so it also serves the user's foreign key; the party has its own
        // index.
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_party_participants_user_id_session_id
                ON party_participants USING btree (user_id, session_id)
            SQL);

        // The people a room remembers, inserted and deleted but never updated.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_room_members (
                room_id uuid NOT NULL,
                user_id uuid NOT NULL,
                remembered_at timestamptz NOT NULL,
                CONSTRAINT party_room_members_pkey PRIMARY KEY (room_id, user_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_room_members_user_id ON party_room_members USING btree (user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE party_rooms (
                id uuid NOT NULL,
                public_id text NOT NULL,
                owner_user_id uuid NOT NULL,
                name text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT party_rooms_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_rooms_name CHECK (char_length(name) >= 1 AND char_length(name) <= 100)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_rooms_owner_user_id ON party_rooms USING btree (owner_user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_rooms_public_id ON party_rooms USING btree (public_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE party_sessions (
                id uuid NOT NULL,
                public_id text NOT NULL,
                host_user_id uuid,
                max_members integer NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                kind text NOT NULL,
                control_shared boolean NOT NULL,
                wait_for_everyone boolean NOT NULL,
                current_item_id uuid,
                play_state text NOT NULL,
                anchor_position double precision NOT NULL,
                anchor_at timestamptz,
                revision bigint NOT NULL,
                state_deadline_kind text,
                state_deadline_at timestamptz,
                deadline_at timestamptz,
                ended_at timestamptz,
                ended_by_administrator boolean NOT NULL,
                room_id uuid,
                CONSTRAINT party_sessions_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_sessions_ended_by_administrator CHECK (
                    (NOT ended_by_administrator) OR ended_at IS NOT NULL),
                CONSTRAINT chk_party_sessions_kind CHECK (kind IN ('watch_party', 'jam')),
                CONSTRAINT chk_party_sessions_play_state CHECK (play_state IN ('playing', 'paused', 'stopped')),
                CONSTRAINT chk_party_sessions_revision CHECK (revision >= 0),
                CONSTRAINT chk_party_sessions_state_deadline CHECK (
                    ((state_deadline_kind IS NULL) = (state_deadline_at IS NULL))
                    AND state_deadline_kind IN ('item_start', 'countdown', 'hold', 'tail_end'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_party_sessions_current_item_id ON party_sessions USING btree (current_item_id)');
        $this->addSql('CREATE INDEX idx_party_sessions_host_user_id ON party_sessions USING btree (host_user_id)');
        $this->addSql('CREATE INDEX idx_party_sessions_room_id ON party_sessions USING btree (room_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_sessions_public_id ON party_sessions USING btree (public_id)');
    }

    private function createOperationsTables(): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE domain_event_outbox (
                id bigint GENERATED BY DEFAULT AS IDENTITY NOT NULL,
                event_class text NOT NULL,
                event_name text NOT NULL,
                payload jsonb NOT NULL,
                created_at timestamptz NOT NULL,
                relayed_at timestamptz,
                attempts integer DEFAULT 0 NOT NULL,
                next_attempt_at timestamptz,
                dead_lettered_at timestamptz,
                lease_token text,
                lease_until timestamptz,
                legacy_review_required boolean DEFAULT false NOT NULL,
                CONSTRAINT domain_event_outbox_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_domain_event_outbox_claim_expiry
                ON domain_event_outbox USING btree (lease_until) WHERE relayed_at IS NULL AND dead_lettered_at IS NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_domain_event_outbox_pending
                ON domain_event_outbox USING btree (created_at) WHERE relayed_at IS NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_domain_event_outbox_retry
                ON domain_event_outbox USING btree (next_attempt_at) WHERE relayed_at IS NULL AND dead_lettered_at IS NULL
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE domain_event_outbox_delivery (
                id bigint GENERATED BY DEFAULT AS IDENTITY NOT NULL,
                channel text NOT NULL,
                notification_id text NOT NULL,
                payload text NOT NULL,
                attempts integer DEFAULT 0 NOT NULL,
                next_attempt_at timestamptz,
                dead_lettered_at timestamptz,
                relayed_at timestamptz,
                lease_token text,
                lease_until timestamptz,
                created_at timestamptz DEFAULT now() NOT NULL,
                CONSTRAINT domain_event_outbox_delivery_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_domain_event_outbox_delivery_channel_notification_id UNIQUE (channel, notification_id),
                CONSTRAINT domain_event_outbox_delivery_channel_check CHECK (channel IN ('email', 'push', 'webhook'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_domain_event_outbox_delivery_pending
                ON domain_event_outbox_delivery USING btree (next_attempt_at, created_at, id, lease_until)
                WHERE relayed_at IS NULL AND dead_lettered_at IS NULL
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE domain_event_outbox_receipt (
                outbox_id bigint NOT NULL,
                consumer text NOT NULL,
                processed_at timestamptz DEFAULT now() NOT NULL,
                CONSTRAINT domain_event_outbox_receipt_pkey PRIMARY KEY (outbox_id, consumer)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE failed_messages (
                id bigint GENERATED BY DEFAULT AS IDENTITY NOT NULL,
                body text NOT NULL,
                headers text NOT NULL,
                queue_name text NOT NULL,
                created_at timestamptz NOT NULL,
                available_at timestamptz NOT NULL,
                delivered_at timestamptz,
                CONSTRAINT failed_messages_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_failed_messages_queue_name_available_at_delivered_at_id
                ON failed_messages USING btree (queue_name, available_at, delivered_at, id)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE job_monitors (
                id uuid NOT NULL,
                job_uuid uuid,
                job_id text NOT NULL,
                name text,
                queue text,
                status text DEFAULT 'queued' NOT NULL,
                queued_at timestamptz,
                started_at timestamptz,
                finished_at timestamptz,
                attempt integer DEFAULT 0 NOT NULL,
                retried boolean DEFAULT false NOT NULL,
                progress integer,
                exception jsonb,
                exception_class text,
                data text,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                data_truncated boolean DEFAULT false NOT NULL,
                audit_log text,
                duration_microseconds bigint GENERATED ALWAYS AS (
                    ((EXTRACT(epoch FROM (finished_at - started_at)) * (1000000)::numeric))::bigint) STORED,
                CONSTRAINT job_monitors_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_job_monitors_job_id UNIQUE (job_id),
                CONSTRAINT chk_job_monitors_finished_at CHECK (finished_at >= started_at),
                CONSTRAINT chk_job_monitors_status CHECK (
                    status IN ('queued', 'running', 'finished', 'failed', 'cancelled'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_job_monitors_name_created_at ON job_monitors USING btree (name, created_at)');
        $this->addSql('CREATE INDEX idx_job_monitors_queue_created_at ON job_monitors USING btree (queue, created_at)');
        $this->addSql('CREATE INDEX idx_job_monitors_status_created_at ON job_monitors USING btree (status, created_at)');

        $this->addSql(<<<'SQL'
            CREATE TABLE query_change_inbox (
                id bigint GENERATED ALWAYS AS IDENTITY NOT NULL,
                family text NOT NULL,
                scope_kind text NOT NULL,
                scope_id text NOT NULL,
                created_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                CONSTRAINT query_change_inbox_pkey PRIMARY KEY (id),
                CONSTRAINT query_change_inbox_scope_id_check CHECK (scope_id <> ''),
                CONSTRAINT query_change_inbox_scope_kind_check CHECK (
                    scope_kind IN ('user', 'library', 'playlist', 'admin', 'global'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_query_change_inbox_created_at ON query_change_inbox USING btree (created_at)');

        $this->addSql(<<<'SQL'
            CREATE TABLE query_scope_revision (
                family text NOT NULL,
                scope_kind text NOT NULL,
                scope_id text NOT NULL,
                revision bigint NOT NULL,
                CONSTRAINT query_scope_revision_pkey PRIMARY KEY (family, scope_kind, scope_id),
                CONSTRAINT query_scope_revision_revision_check CHECK (revision > 0),
                CONSTRAINT query_scope_revision_scope_id_check CHECK (scope_id <> ''),
                CONSTRAINT query_scope_revision_scope_kind_check CHECK (
                    scope_kind IN ('user', 'library', 'playlist', 'admin', 'global'))
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE scheduled_jobs (
                id uuid NOT NULL,
                revision uuid NOT NULL,
                recovery_after timestamptz DEFAULT clock_timestamp() NOT NULL,
                evaluated_through timestamptz,
                name text NOT NULL,
                expression text NOT NULL,
                job_type text NOT NULL,
                command text NOT NULL,
                status text DEFAULT 'active' NOT NULL,
                description text,
                parameters json DEFAULT '[]'::json NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                last_run_at timestamptz,
                next_run_at timestamptz,
                last_result text,
                run_count integer DEFAULT 0 NOT NULL,
                last_failure_at timestamptz,
                last_error text,
                public_id text NOT NULL,
                CONSTRAINT scheduled_jobs_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_scheduled_jobs_public_id UNIQUE (public_id),
                CONSTRAINT scheduled_jobs_evaluated_through_check CHECK (
                    evaluated_through IS NULL
                    OR (
                        isfinite(evaluated_through) AND (evaluated_through = date_trunc('minute', evaluated_through, 'UTC')))),
                CONSTRAINT scheduled_jobs_recovery_after_check CHECK (isfinite(recovery_after))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_scheduled_jobs_next_run_at ON scheduled_jobs USING btree (next_run_at)');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_scheduled_jobs_recovery_after_id
                ON scheduled_jobs USING btree (recovery_after, id) WHERE status = 'active'
            SQL);
        $this->addSql('CREATE INDEX idx_scheduled_jobs_status ON scheduled_jobs USING btree (status)');

        $this->addSql(<<<'SQL'
            CREATE TABLE scheduler_occurrence_executions (
                occurrence_id uuid NOT NULL,
                job_id uuid NOT NULL,
                attempt_id uuid NOT NULL,
                deployment_namespace text NOT NULL,
                deployment_boot_id text NOT NULL,
                deployment_epoch bigint NOT NULL,
                started_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                returned_at timestamptz,
                CONSTRAINT scheduler_occurrence_executions_pkey PRIMARY KEY (occurrence_id),
                CONSTRAINT uniq_scheduler_occurrence_executions_attempt_id UNIQUE (attempt_id),
                CONSTRAINT scheduler_occurrence_executions_deployment_boot_id_check CHECK (
                    deployment_boot_id ~ '^[0-9a-f]{32}$'),
                CONSTRAINT scheduler_occurrence_executions_deployment_epoch_check CHECK (deployment_epoch > 0),
                CONSTRAINT scheduler_occurrence_executions_deployment_namespace_check CHECK (
                    deployment_namespace ~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$')
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_scheduler_occurrence_executions_unresolved_job
                ON scheduler_occurrence_executions USING btree (job_id) WHERE returned_at IS NULL
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE scheduler_occurrences (
                id uuid NOT NULL,
                job_id uuid NOT NULL,
                scheduled_for timestamptz NOT NULL,
                origin text DEFAULT 'scheduled' NOT NULL,
                job_type text NOT NULL,
                command text NOT NULL,
                parameters json NOT NULL,
                dispatch_after timestamptz DEFAULT clock_timestamp() NOT NULL,
                dispatch_token uuid,
                dispatched_at timestamptz,
                created_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                public_id text NOT NULL,
                job_public_id text NOT NULL,
                CONSTRAINT scheduler_occurrences_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_scheduler_occurrences_id_job_id UNIQUE (id, job_id),
                CONSTRAINT uniq_scheduler_occurrences_public_id UNIQUE (public_id),
                CONSTRAINT scheduler_occurrences_command_check CHECK (
                    octet_length(command) >= 1 AND octet_length(command) <= 512),
                CONSTRAINT scheduler_occurrences_job_type_check CHECK (job_type IN ('messenger', 'console')),
                CONSTRAINT scheduler_occurrences_origin_check CHECK (origin IN ('scheduled', 'manual')),
                CONSTRAINT scheduler_occurrences_parameters_check CHECK (
                    json_typeof(parameters) IN ('object', 'array') AND (octet_length((parameters)::text) <= 16384)),
                CONSTRAINT scheduler_occurrences_scheduled_for_check CHECK (
                    scheduled_for = date_trunc('minute', scheduled_for, 'UTC'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_scheduler_occurrences_pending_dispatch
                ON scheduler_occurrences USING btree (dispatch_after, scheduled_for, id) WHERE dispatched_at IS NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_scheduler_occurrences_scheduled_job_minute
                ON scheduler_occurrences USING btree (job_id, scheduled_for) WHERE origin = 'scheduled'
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE server_instances (
                id uuid NOT NULL,
                public_id text NOT NULL,
                server_url text NOT NULL,
                name text NOT NULL,
                api_key text NOT NULL,
                version text NOT NULL,
                status text DEFAULT 'online' NOT NULL,
                last_heartbeat_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT server_instances_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_server_instances_public_id ON server_instances USING btree (public_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_server_instances_server_url ON server_instances USING btree (server_url)');

        $this->addSql(<<<'SQL'
            CREATE TABLE system_settings (
                key text NOT NULL,
                value jsonb NOT NULL,
                updated_at timestamptz DEFAULT now() NOT NULL,
                CONSTRAINT system_settings_pkey PRIMARY KEY (key)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE worker_deployment_boots (
                namespace text NOT NULL,
                boot_id text NOT NULL,
                daemon_id text NOT NULL,
                manifest_hash text,
                created_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                retirement_requested_at timestamptz,
                retired_at timestamptz,
                imported_singleton boolean DEFAULT false NOT NULL,
                deployment_profile_fingerprint text,
                CONSTRAINT worker_deployment_boots_pkey PRIMARY KEY (namespace, boot_id),
                CONSTRAINT uniq_worker_deployment_boots_namespace_boot_id_daemon_id UNIQUE (namespace, boot_id, daemon_id),
                CONSTRAINT chk_worker_deployment_boots_deployment_profile_fingerprint CHECK (
                    deployment_profile_fingerprint ~ '^[0-9a-f]{16}$'),
                CONSTRAINT worker_deployment_boots_boot_id_check CHECK (boot_id ~ '^[0-9a-f]{32}$'),
                CONSTRAINT worker_deployment_boots_check CHECK (retired_at IS NULL OR retirement_requested_at IS NOT NULL),
                CONSTRAINT worker_deployment_boots_check1 CHECK (
                    ((NOT imported_singleton) AND manifest_hash IS NOT NULL)
                    OR (imported_singleton AND retired_at IS NOT NULL)),
                CONSTRAINT worker_deployment_boots_daemon_id_check CHECK (daemon_id ~ '^[A-Za-z0-9_.:-]{1,128}$'),
                CONSTRAINT worker_deployment_boots_manifest_hash_check CHECK (manifest_hash ~ '^[0-9a-f]{16}$'),
                CONSTRAINT worker_deployment_boots_namespace_check CHECK (namespace ~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$')
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_worker_deployment_boots_live_namespace
                ON worker_deployment_boots USING btree (namespace) WHERE retired_at IS NULL
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE worker_deployment_containers (
                namespace text NOT NULL,
                boot_id text NOT NULL,
                daemon_id text NOT NULL,
                container_id text NOT NULL,
                created_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                start_claimed_at timestamptz,
                unit text NOT NULL,
                CONSTRAINT worker_deployment_containers_pkey PRIMARY KEY (namespace, boot_id, unit),
                CONSTRAINT uniq_worker_deployment_containers_binding UNIQUE (
                    namespace, boot_id, unit, daemon_id, container_id),
                CONSTRAINT uniq_worker_deployment_containers_daemon_id_container_id UNIQUE (daemon_id, container_id),
                CONSTRAINT chk_worker_deployment_containers_unit CHECK (unit IN ('control', 'execution')),
                CONSTRAINT worker_deployment_containers_boot_id_check CHECK (boot_id ~ '^[0-9a-f]{32}$'),
                CONSTRAINT worker_deployment_containers_container_id_check CHECK (container_id ~ '^[0-9a-f]{64}$'),
                CONSTRAINT worker_deployment_containers_daemon_id_check CHECK (daemon_id ~ '^[A-Za-z0-9_.:-]{1,128}$'),
                CONSTRAINT worker_deployment_containers_namespace_check CHECK (
                    namespace ~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$')
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE worker_deployment_creations (
                namespace text NOT NULL,
                boot_id text NOT NULL,
                daemon_id text NOT NULL,
                recipe_hash text,
                created_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                unit text NOT NULL,
                claimed_at timestamptz,
                cancelled_at timestamptz,
                CONSTRAINT worker_deployment_creations_pkey PRIMARY KEY (namespace, boot_id, unit),
                CONSTRAINT uniq_worker_deployment_creations_binding UNIQUE (namespace, boot_id, unit, daemon_id),
                CONSTRAINT chk_worker_deployment_creations_state CHECK (
                    (claimed_at IS NULL OR (recipe_hash IS NOT NULL AND cancelled_at IS NULL))
                    AND (recipe_hash IS NOT NULL OR (cancelled_at IS NOT NULL AND claimed_at IS NULL))),
                CONSTRAINT chk_worker_deployment_creations_unit CHECK (unit IN ('control', 'execution')),
                CONSTRAINT worker_deployment_creations_boot_id_check CHECK (boot_id ~ '^[0-9a-f]{32}$'),
                CONSTRAINT worker_deployment_creations_daemon_id_check CHECK (daemon_id ~ '^[A-Za-z0-9_.:-]{1,128}$'),
                CONSTRAINT worker_deployment_creations_namespace_check CHECK (
                    namespace ~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$'),
                CONSTRAINT worker_deployment_creations_recipe_hash_check CHECK (recipe_hash ~ '^[0-9a-f]{64}$')
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE worker_deployment_leases (
                namespace text NOT NULL,
                owner_boot_id text NOT NULL,
                epoch bigint NOT NULL,
                state text NOT NULL,
                expires_at timestamptz NOT NULL,
                CONSTRAINT worker_deployment_leases_pkey PRIMARY KEY (namespace),
                CONSTRAINT worker_deployment_leases_epoch_check CHECK (epoch > 0),
                CONSTRAINT worker_deployment_leases_namespace_check CHECK (
                    namespace ~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$'),
                CONSTRAINT worker_deployment_leases_owner_boot_id_check CHECK (owner_boot_id ~ '^[0-9a-f]{32}$'),
                CONSTRAINT worker_deployment_leases_state_check CHECK (state IN ('active', 'available'))
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE worker_deployment_retirements (
                namespace text NOT NULL,
                boot_id text NOT NULL,
                daemon_id text NOT NULL,
                container_id text NOT NULL,
                intended_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                completed_at timestamptz,
                unit text NOT NULL,
                CONSTRAINT worker_deployment_retirements_pkey PRIMARY KEY (namespace, boot_id, unit),
                CONSTRAINT uniq_worker_deployment_retirements_daemon_id_container_id UNIQUE (daemon_id, container_id),
                CONSTRAINT chk_worker_deployment_retirements_unit CHECK (unit IN ('control', 'execution')),
                CONSTRAINT worker_deployment_retirements_boot_id_check CHECK (boot_id ~ '^[0-9a-f]{32}$'),
                CONSTRAINT worker_deployment_retirements_container_id_check CHECK (container_id ~ '^[0-9a-f]{64}$'),
                CONSTRAINT worker_deployment_retirements_daemon_id_check CHECK (daemon_id ~ '^[A-Za-z0-9_.:-]{1,128}$'),
                CONSTRAINT worker_deployment_retirements_namespace_check CHECK (
                    namespace ~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$')
            )
            SQL);
    }

    private function createForeignKeys(): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY album_loves
                ADD CONSTRAINT fk_album_loves_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY album_loves
                ADD CONSTRAINT fk_album_loves_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY album_match_states
                ADD CONSTRAINT fk_album_match_states_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY albums
                ADD CONSTRAINT fk_albums_cover_image_id FOREIGN KEY (cover_image_id) REFERENCES images(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY albums
                ADD CONSTRAINT fk_albums_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY artist_album
                ADD CONSTRAINT fk_artist_album_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY artist_album
                ADD CONSTRAINT fk_artist_album_artist_id FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY artist_loves
                ADD CONSTRAINT fk_artist_loves_artist_id FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY artist_loves
                ADD CONSTRAINT fk_artist_loves_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY artist_song
                ADD CONSTRAINT fk_artist_song_artist_id FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY artist_song
                ADD CONSTRAINT fk_artist_song_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY artists
                ADD CONSTRAINT fk_artists_cover_image_id FOREIGN KEY (cover_image_id) REFERENCES images(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_intro_decisions
                ADD CONSTRAINT fk_catalog_intro_decisions_link_id FOREIGN KEY (link_id) REFERENCES video_placement_episode(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_intro_runs
                ADD CONSTRAINT fk_catalog_intro_runs_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_intro_runs
                ADD CONSTRAINT fk_catalog_intro_runs_season_id FOREIGN KEY (season_id) REFERENCES tv_seasons(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_intro_windows
                ADD CONSTRAINT fk_catalog_intro_windows_library_id_season_id FOREIGN KEY (library_id, season_id) REFERENCES catalog_intro_runs(library_id, season_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_outro_decisions
                ADD CONSTRAINT fk_catalog_outro_decisions_library_id_season_id FOREIGN KEY (library_id, season_id) REFERENCES catalog_outro_runs(library_id, season_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_outro_decisions
                ADD CONSTRAINT fk_catalog_outro_decisions_link_id FOREIGN KEY (link_id) REFERENCES video_placement_episode(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_outro_runs
                ADD CONSTRAINT fk_catalog_outro_runs_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_outro_runs
                ADD CONSTRAINT fk_catalog_outro_runs_season_id FOREIGN KEY (season_id) REFERENCES tv_seasons(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY catalog_outro_windows
                ADD CONSTRAINT fk_catalog_outro_windows_library_id_season_id FOREIGN KEY (library_id, season_id) REFERENCES catalog_outro_runs(library_id, season_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY companion_associations
                ADD CONSTRAINT fk_companion_associations_device_id_user_id FOREIGN KEY (device_id, user_id) REFERENCES devices(device_id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY companion_associations
                ADD CONSTRAINT fk_companion_associations_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY companion_pairing_codes
                ADD CONSTRAINT fk_companion_pairing_codes_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY country_subscriptions
                ADD CONSTRAINT fk_country_subscriptions_source_id FOREIGN KEY (source_id) REFERENCES radio_sources(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY country_subscriptions
                ADD CONSTRAINT fk_country_subscriptions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY devices
                ADD CONSTRAINT fk_devices_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY disc_menu_sessions
                ADD CONSTRAINT fk_disc_menu_sessions_owner_user_id FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY disc_menu_sessions
                ADD CONSTRAINT fk_disc_menu_sessions_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY domain_event_outbox_receipt
                ADD CONSTRAINT fk_domain_event_outbox_receipt_outbox_id FOREIGN KEY (outbox_id) REFERENCES domain_event_outbox(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY download_estimates
                ADD CONSTRAINT fk_download_estimates_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY download_estimates
                ADD CONSTRAINT fk_download_estimates_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY download_presets
                ADD CONSTRAINT fk_download_presets_device_public_id_user_id FOREIGN KEY (device_public_id, user_id) REFERENCES devices(public_id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY download_presets
                ADD CONSTRAINT fk_download_presets_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY email_verification_tokens
                ADD CONSTRAINT fk_email_verification_tokens_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY episode_person_credit_state
                ADD CONSTRAINT fk_episode_person_credit_state_episode_id FOREIGN KEY (episode_id) REFERENCES tv_episodes(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY episode_person_credits
                ADD CONSTRAINT fk_episode_person_credits_episode_id FOREIGN KEY (episode_id) REFERENCES tv_episodes(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY episode_person_credits
                ADD CONSTRAINT fk_episode_person_credits_person_id FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY eq_device_profiles
                ADD CONSTRAINT fk_eq_device_profiles_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY eq_output_assignments
                ADD CONSTRAINT fk_eq_output_assignments_device_public_id_user_id FOREIGN KEY (device_public_id, user_id) REFERENCES devices(public_id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY eq_output_assignments
                ADD CONSTRAINT fk_eq_output_assignments_profile_public_id_user_id FOREIGN KEY (profile_public_id, user_id) REFERENCES eq_device_profiles(public_id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY eq_output_assignments
                ADD CONSTRAINT fk_eq_output_assignments_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY eq_profile_recoveries
                ADD CONSTRAINT fk_eq_profile_recoveries_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY genre_album
                ADD CONSTRAINT fk_genre_album_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY genre_album
                ADD CONSTRAINT fk_genre_album_genre_id FOREIGN KEY (genre_id) REFERENCES genres(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY genre_movie
                ADD CONSTRAINT fk_genre_movie_genre_id FOREIGN KEY (genre_id) REFERENCES genres(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY genre_movie
                ADD CONSTRAINT fk_genre_movie_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY genre_song
                ADD CONSTRAINT fk_genre_song_genre_id FOREIGN KEY (genre_id) REFERENCES genres(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY genre_song
                ADD CONSTRAINT fk_genre_song_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY genres
                ADD CONSTRAINT fk_genres_parent_id FOREIGN KEY (parent_id) REFERENCES genres(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY guest_setup_tokens
                ADD CONSTRAINT fk_guest_setup_tokens_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY images
                ADD CONSTRAINT fk_images_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY images
                ADD CONSTRAINT fk_images_artist_id FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY images
                ADD CONSTRAINT fk_images_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY images
                ADD CONSTRAINT fk_images_playlist_id FOREIGN KEY (playlist_id) REFERENCES playlists(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY library_disc_backups
                ADD CONSTRAINT fk_library_disc_backups_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY library_file_index
                ADD CONSTRAINT fk_library_file_index_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY library_provider_orders
                ADD CONSTRAINT fk_library_provider_orders_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY listening_sessions
                ADD CONSTRAINT fk_listening_sessions_active_incarnation_id_user_id FOREIGN KEY (active_incarnation_id, user_id) REFERENCES playback_destination_incarnations(id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY listening_sessions
                ADD CONSTRAINT fk_listening_sessions_selected_destination_id_user_id FOREIGN KEY (selected_destination_id, user_id) REFERENCES playback_destinations(id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY listening_sessions
                ADD CONSTRAINT fk_listening_sessions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY lyrics
                ADD CONSTRAINT fk_lyrics_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY media_activities
                ADD CONSTRAINT fk_media_activities_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY media_activities
                ADD CONSTRAINT fk_media_activities_artist_id FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY media_activities
                ADD CONSTRAINT fk_media_activities_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY media_activities
                ADD CONSTRAINT fk_media_activities_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY media_activities
                ADD CONSTRAINT fk_media_activities_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY member_series_audio_preferences
                ADD CONSTRAINT fk_member_series_audio_preferences_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY member_series_audio_preferences
                ADD CONSTRAINT fk_member_series_audio_preferences_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY member_series_subtitle_preferences
                ADD CONSTRAINT fk_member_series_subtitle_preferences_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY member_series_subtitle_preferences
                ADD CONSTRAINT fk_member_series_subtitle_preferences_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movie_loves
                ADD CONSTRAINT fk_movie_loves_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movie_loves
                ADD CONSTRAINT fk_movie_loves_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movie_person_credit_state
                ADD CONSTRAINT fk_movie_person_credit_state_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movie_person_credits
                ADD CONSTRAINT fk_movie_person_credits_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movie_person_credits
                ADD CONSTRAINT fk_movie_person_credits_person_id FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movie_video
                ADD CONSTRAINT fk_movie_video_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movie_video
                ADD CONSTRAINT fk_movie_video_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY movies
                ADD CONSTRAINT fk_movies_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY notification_preferences
                ADD CONSTRAINT fk_notification_preferences_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY notifications
                ADD CONSTRAINT fk_notifications_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_access_tokens
                ADD CONSTRAINT fk_oauth_access_tokens_client_id FOREIGN KEY (client_id) REFERENCES oauth_clients(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_access_tokens
                ADD CONSTRAINT fk_oauth_access_tokens_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_auth_codes
                ADD CONSTRAINT fk_oauth_auth_codes_client_id FOREIGN KEY (client_id) REFERENCES oauth_clients(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_auth_codes
                ADD CONSTRAINT fk_oauth_auth_codes_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_clients
                ADD CONSTRAINT fk_oauth_clients_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_device_codes
                ADD CONSTRAINT fk_oauth_device_codes_client_id FOREIGN KEY (client_id) REFERENCES oauth_clients(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_device_codes
                ADD CONSTRAINT fk_oauth_device_codes_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_pushed_authorization_requests
                ADD CONSTRAINT fk_oauth_pushed_authorization_requests_client_id FOREIGN KEY (client_id) REFERENCES oauth_clients(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_refresh_tokens
                ADD CONSTRAINT fk_oauth_refresh_tokens_access_token_id FOREIGN KEY (access_token_id) REFERENCES oauth_access_tokens(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_refresh_tokens
                ADD CONSTRAINT fk_oauth_refresh_tokens_previous_refresh_token_id FOREIGN KEY (previous_refresh_token_id) REFERENCES oauth_refresh_tokens(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY oauth_token_metadata
                ADD CONSTRAINT fk_oauth_token_metadata_token_id FOREIGN KEY (token_id) REFERENCES oauth_access_tokens(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY offline_downloads
                ADD CONSTRAINT fk_offline_downloads_device_public_id_user_id FOREIGN KEY (device_public_id, user_id) REFERENCES devices(public_id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY offline_downloads
                ADD CONSTRAINT fk_offline_downloads_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY offline_downloads
                ADD CONSTRAINT fk_offline_downloads_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY pairing_sessions
                ADD CONSTRAINT fk_pairing_sessions_server_id FOREIGN KEY (server_id) REFERENCES server_instances(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_bars
                ADD CONSTRAINT fk_party_bars_session_id FOREIGN KEY (session_id) REFERENCES party_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_bars
                ADD CONSTRAINT fk_party_bars_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_command_receipts
                ADD CONSTRAINT fk_party_command_receipts_session_id FOREIGN KEY (session_id) REFERENCES party_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_events
                ADD CONSTRAINT fk_party_events_session_id FOREIGN KEY (session_id) REFERENCES party_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_events
                ADD CONSTRAINT fk_party_events_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_invitations
                ADD CONSTRAINT fk_party_invitations_session_id FOREIGN KEY (session_id) REFERENCES party_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_invitations
                ADD CONSTRAINT fk_party_invitations_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_items
                ADD CONSTRAINT fk_party_items_added_by FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_items
                ADD CONSTRAINT fk_party_items_session_id FOREIGN KEY (session_id) REFERENCES party_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_items
                ADD CONSTRAINT fk_party_items_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_items
                ADD CONSTRAINT fk_party_items_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_join_requests
                ADD CONSTRAINT fk_party_join_requests_session_id FOREIGN KEY (session_id) REFERENCES party_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_join_requests
                ADD CONSTRAINT fk_party_join_requests_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_participants
                ADD CONSTRAINT fk_party_participants_session_id FOREIGN KEY (session_id) REFERENCES party_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_participants
                ADD CONSTRAINT fk_party_participants_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_room_members
                ADD CONSTRAINT fk_party_room_members_room_id FOREIGN KEY (room_id) REFERENCES party_rooms(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_room_members
                ADD CONSTRAINT fk_party_room_members_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        // A room goes with its owner's account; the account's departure deletes the room's ended
        // parties first, which room_id alone would only detach.
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_rooms
                ADD CONSTRAINT fk_party_rooms_owner_user_id FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_sessions
                ADD CONSTRAINT fk_party_sessions_current_item_id FOREIGN KEY (current_item_id) REFERENCES party_items(id) ON DELETE SET NULL
            SQL);
        // A party outlives its host's account; the host role passes on before the account goes.
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_sessions
                ADD CONSTRAINT fk_party_sessions_host_user_id FOREIGN KEY (host_user_id) REFERENCES users(id) ON DELETE SET NULL
            SQL);
        // A running party outlives its room's deletion, without the room.
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY party_sessions
                ADD CONSTRAINT fk_party_sessions_room_id FOREIGN KEY (room_id) REFERENCES party_rooms(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY passkeys
                ADD CONSTRAINT fk_passkeys_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY password_reset_tokens
                ADD CONSTRAINT fk_password_reset_tokens_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY people
                ADD CONSTRAINT fk_people_image_id FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY person_artist_links
                ADD CONSTRAINT fk_person_artist_links_artist_id FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY person_artist_links
                ADD CONSTRAINT fk_person_artist_links_person_id FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY person_external_ids
                ADD CONSTRAINT fk_person_external_ids_person_id FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY person_id_aliases
                ADD CONSTRAINT fk_person_id_aliases_person_id FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY personal_movie_collection_items
                ADD CONSTRAINT fk_personal_movie_collection_items_collection_id FOREIGN KEY (collection_id) REFERENCES personal_movie_collections(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY personal_movie_collection_items
                ADD CONSTRAINT fk_personal_movie_collection_items_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY personal_movie_collections
                ADD CONSTRAINT fk_personal_movie_collections_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playback_commands
                ADD CONSTRAINT fk_playback_commands_incarnation_id_user_id FOREIGN KEY (incarnation_id, user_id) REFERENCES playback_destination_incarnations(id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playback_commands
                ADD CONSTRAINT fk_playback_commands_session_id_user_id FOREIGN KEY (session_id, user_id) REFERENCES listening_sessions(id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playback_destination_incarnations
                ADD CONSTRAINT fk_playback_destination_incarnations_destination_id_user_id FOREIGN KEY (destination_id, user_id) REFERENCES playback_destinations(id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playback_destinations
                ADD CONSTRAINT fk_playback_destinations_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playback_transfers
                ADD CONSTRAINT fk_playback_transfers_session_id_user_id FOREIGN KEY (session_id, user_id) REFERENCES listening_sessions(id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playback_transfers
                ADD CONSTRAINT fk_playback_transfers_source_incarnation_id_user_id FOREIGN KEY (source_incarnation_id, user_id) REFERENCES playback_destination_incarnations(id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playback_transfers
                ADD CONSTRAINT fk_playback_transfers_target_incarnation_id_user_id FOREIGN KEY (target_incarnation_id, user_id) REFERENCES playback_destination_incarnations(id, user_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playlist_collaborators
                ADD CONSTRAINT fk_playlist_collaborators_playlist_id FOREIGN KEY (playlist_id) REFERENCES playlists(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playlist_collaborators
                ADD CONSTRAINT fk_playlist_collaborators_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playlist_song
                ADD CONSTRAINT fk_playlist_song_playlist_id FOREIGN KEY (playlist_id) REFERENCES playlists(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playlist_song
                ADD CONSTRAINT fk_playlist_song_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playlist_statistics
                ADD CONSTRAINT fk_playlist_statistics_playlist_id FOREIGN KEY (playlist_id) REFERENCES playlists(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY playlists
                ADD CONSTRAINT fk_playlists_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY preference_history
                ADD CONSTRAINT fk_preference_history_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY push_subscriptions
                ADD CONSTRAINT fk_push_subscriptions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY radio_sessions
                ADD CONSTRAINT fk_radio_sessions_active_station_id FOREIGN KEY (active_station_id) REFERENCES radio_stations(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY radio_sessions
                ADD CONSTRAINT fk_radio_sessions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY radio_stations
                ADD CONSTRAINT fk_radio_stations_source_id FOREIGN KEY (source_id) REFERENCES radio_sources(id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY receiver_playback_grants
                ADD CONSTRAINT fk_receiver_playback_grants_destination_id_user_id FOREIGN KEY (destination_id, user_id) REFERENCES playback_destinations(id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY receiver_playback_grants
                ADD CONSTRAINT fk_receiver_playback_grants_session_id_user_id FOREIGN KEY (session_id, user_id) REFERENCES listening_sessions(id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY receiver_playback_grants
                ADD CONSTRAINT fk_receiver_playback_grants_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY recommendation_jobs
                ADD CONSTRAINT fk_recommendation_jobs_original_job_id FOREIGN KEY (original_job_id) REFERENCES recommendation_jobs(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY recommendation_jobs
                ADD CONSTRAINT fk_recommendation_jobs_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY recommendations
                ADD CONSTRAINT fk_recommendations_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY resume_positions
                ADD CONSTRAINT fk_resume_positions_origin_episode_id FOREIGN KEY (origin_episode_id) REFERENCES tv_episodes(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY resume_positions
                ADD CONSTRAINT fk_resume_positions_origin_movie_id FOREIGN KEY (origin_movie_id) REFERENCES movies(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY resume_positions
                ADD CONSTRAINT fk_resume_positions_origin_placement_id FOREIGN KEY (origin_placement_id) REFERENCES video_placements(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY resume_positions
                ADD CONSTRAINT fk_resume_positions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY resume_positions
                ADD CONSTRAINT fk_resume_positions_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY scheduler_occurrence_executions
                ADD CONSTRAINT fk_scheduler_occurrence_executions_occurrence_id_job_id FOREIGN KEY (occurrence_id, job_id) REFERENCES scheduler_occurrences(id, job_id) ON DELETE RESTRICT
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY series_person_credit_state
                ADD CONSTRAINT fk_series_person_credit_state_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY series_person_credits
                ADD CONSTRAINT fk_series_person_credits_person_id FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY series_person_credits
                ADD CONSTRAINT fk_series_person_credits_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY series_viewing_progress
                ADD CONSTRAINT fk_series_viewing_progress_completed_episode_id FOREIGN KEY (completed_episode_id) REFERENCES tv_episodes(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY series_viewing_progress
                ADD CONSTRAINT fk_series_viewing_progress_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY series_viewing_progress
                ADD CONSTRAINT fk_series_viewing_progress_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY song_loves
                ADD CONSTRAINT fk_song_loves_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY song_loves
                ADD CONSTRAINT fk_song_loves_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY songs
                ADD CONSTRAINT fk_songs_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY starred_stations
                ADD CONSTRAINT fk_starred_stations_station_id FOREIGN KEY (station_id) REFERENCES radio_stations(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY starred_stations
                ADD CONSTRAINT fk_starred_stations_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY subsonic_credentials
                ADD CONSTRAINT fk_subsonic_credentials_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY third_party_credentials
                ADD CONSTRAINT fk_third_party_credentials_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_control_receipts
                ADD CONSTRAINT fk_transcode_control_receipts_session_id FOREIGN KEY (session_id) REFERENCES transcode_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_jobs
                ADD CONSTRAINT fk_transcode_jobs_owner_user_id FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_jobs
                ADD CONSTRAINT fk_transcode_jobs_party_id FOREIGN KEY (party_id) REFERENCES party_sessions(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_jobs
                ADD CONSTRAINT fk_transcode_jobs_party_item_id FOREIGN KEY (party_item_id) REFERENCES party_items(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_jobs
                ADD CONSTRAINT fk_transcode_jobs_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_runtime_state
                ADD CONSTRAINT fk_transcode_runtime_state_job_id FOREIGN KEY (job_id) REFERENCES transcode_jobs(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_runtime_state
                ADD CONSTRAINT fk_transcode_runtime_state_session_id FOREIGN KEY (session_id) REFERENCES transcode_sessions(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_sessions
                ADD CONSTRAINT fk_transcode_sessions_job_id FOREIGN KEY (job_id) REFERENCES transcode_jobs(id) ON DELETE CASCADE
            SQL);
        // Deleting the party or its item only clears the record: the playback then has no party
        // grant to fall back on, and the party's slot count skips it.
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_sessions
                ADD CONSTRAINT fk_transcode_sessions_party_id FOREIGN KEY (party_id) REFERENCES party_sessions(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_sessions
                ADD CONSTRAINT fk_transcode_sessions_party_item_id FOREIGN KEY (party_item_id) REFERENCES party_items(id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_sessions
                ADD CONSTRAINT fk_transcode_sessions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY transcode_sessions
                ADD CONSTRAINT fk_transcode_sessions_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY tv_episodes
                ADD CONSTRAINT fk_tv_episodes_season_id FOREIGN KEY (season_id) REFERENCES tv_seasons(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY tv_episodes
                ADD CONSTRAINT fk_tv_episodes_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY tv_seasons
                ADD CONSTRAINT fk_tv_seasons_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY tv_series
                ADD CONSTRAINT fk_tv_series_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY user_library_access
                ADD CONSTRAINT fk_user_library_access_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY user_library_access
                ADD CONSTRAINT fk_user_library_access_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY user_settings
                ADD CONSTRAINT fk_user_settings_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY user_sidebar_configs
                ADD CONSTRAINT fk_user_sidebar_configs_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_disc_titles
                ADD CONSTRAINT fk_video_disc_titles_disc_backup_id FOREIGN KEY (disc_backup_id) REFERENCES library_disc_backups(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_disc_titles
                ADD CONSTRAINT fk_video_disc_titles_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_match_states
                ADD CONSTRAINT fk_video_match_states_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_match_states
                ADD CONSTRAINT fk_video_match_states_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_placement_episode
                ADD CONSTRAINT fk_video_placement_episode_episode_id FOREIGN KEY (episode_id) REFERENCES tv_episodes(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_placement_episode
                ADD CONSTRAINT fk_video_placement_episode_placement_id FOREIGN KEY (placement_id) REFERENCES video_placements(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_placements
                ADD CONSTRAINT fk_video_placements_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_placements
                ADD CONSTRAINT fk_video_placements_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_placements
                ADD CONSTRAINT fk_video_placements_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY video_placements
                ADD CONSTRAINT fk_video_placements_video_id FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE RESTRICT
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY watched_marks
                ADD CONSTRAINT fk_watched_marks_episode_id FOREIGN KEY (episode_id) REFERENCES tv_episodes(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY watched_marks
                ADD CONSTRAINT fk_watched_marks_movie_id FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY watched_marks
                ADD CONSTRAINT fk_watched_marks_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY webhook_delivery_logs
                ADD CONSTRAINT fk_webhook_delivery_logs_webhook_id FOREIGN KEY (webhook_id) REFERENCES webhooks(id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY worker_deployment_containers
                ADD CONSTRAINT fk_worker_deployment_containers_creation FOREIGN KEY (namespace, boot_id, unit, daemon_id) REFERENCES worker_deployment_creations(namespace, boot_id, unit, daemon_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY worker_deployment_creations
                ADD CONSTRAINT fk_worker_deployment_creations_namespace_boot_id_daemon_id FOREIGN KEY (namespace, boot_id, daemon_id) REFERENCES worker_deployment_boots(namespace, boot_id, daemon_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY worker_deployment_retirements
                ADD CONSTRAINT fk_worker_deployment_retirements_binding FOREIGN KEY (namespace, boot_id, unit, daemon_id, container_id) REFERENCES worker_deployment_containers(namespace, boot_id, unit, daemon_id, container_id)
            SQL);
    }

    private function createFunctions(): void
    {
        $this->addSql(<<<'SQL'
            CREATE FUNCTION catalog_dirty_intro_seasons() RETURNS trigger
                LANGUAGE plpgsql
                AS $$
            DECLARE previous JSONB; current_row JSONB; old_library UUID; new_library UUID;
            BEGIN
             IF TG_OP <> 'INSERT' THEN previous := to_jsonb(OLD); END IF;
             IF TG_OP <> 'DELETE' THEN current_row := to_jsonb(NEW); END IF;
             IF TG_TABLE_NAME = 'library_file_index' AND TG_OP = 'UPDATE' AND
               (previous->>'hash', previous->>'path', previous->>'available', previous->>'library_id') IS NOT DISTINCT FROM
               (current_row->>'hash', current_row->>'path', current_row->>'available', current_row->>'library_id') THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'video_placements' AND
               (previous->>'library_id', previous->>'series_id', previous->>'video_id', previous->>'relative_path') IS NOT DISTINCT FROM
               (current_row->>'library_id', current_row->>'series_id', current_row->>'video_id', current_row->>'relative_path') THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'tv_episodes' AND
               (previous->>'series_id', previous->>'season_id', previous->>'retired') IS NOT DISTINCT FROM
               (current_row->>'series_id', current_row->>'season_id', current_row->>'retired') THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'tv_seasons' AND
               previous->>'series_id' IS NOT DISTINCT FROM current_row->>'series_id' THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'videos' AND
               (previous->>'hash', previous->'probe') IS NOT DISTINCT FROM
               (current_row->>'hash', current_row->'probe') THEN RETURN NULL; END IF;
             IF TG_TABLE_NAME = 'libraries' THEN
               IF (OLD.intro_analysis_enabled, OLD.path) IS NOT DISTINCT FROM (NEW.intro_analysis_enabled, NEW.path) THEN RETURN NULL; END IF;
               -- A disable invalidates the active generation even if it is immediately enabled again.
               IF NOT NEW.intro_analysis_enabled THEN
                 UPDATE catalog_intro_runs SET requested_generation = requested_generation + 1, progress = '{}', scratch_bytes = 0, due_at = clock_timestamp() WHERE library_id = NEW.id;
                 DELETE FROM catalog_intro_windows WHERE library_id = NEW.id;
                 RETURN NULL;
               END IF;
               old_library := NEW.id; new_library := NEW.id;
             ELSIF TG_TABLE_NAME IN ('video_placements', 'library_file_index') THEN
               old_library := (previous->>'library_id')::uuid; new_library := (current_row->>'library_id')::uuid;
             ELSIF TG_TABLE_NAME = 'video_placement_episode' THEN
               SELECT library_id INTO old_library FROM video_placements WHERE id = (previous->>'placement_id')::uuid;
               SELECT library_id INTO new_library FROM video_placements WHERE id = (current_row->>'placement_id')::uuid;
             ELSIF TG_TABLE_NAME IN ('tv_episodes','tv_seasons') THEN
               SELECT library_id INTO old_library FROM tv_series WHERE id = (previous->>'series_id')::uuid;
               SELECT library_id INTO new_library FROM tv_series WHERE id = (current_row->>'series_id')::uuid;
             END IF;
             INSERT INTO catalog_intro_runs (library_id, season_id)
             SELECT series.library_id, season.id FROM tv_seasons season JOIN tv_series series ON series.id = season.series_id
             JOIN libraries library ON library.id = series.library_id
             WHERE library.intro_analysis_enabled AND (TG_TABLE_NAME = 'videos' OR series.library_id IN (old_library, new_library)) AND (
             TG_TABLE_NAME = 'libraries'
             OR (TG_TABLE_NAME = 'videos' AND EXISTS (SELECT 1 FROM video_placements p JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id WHERE episode.season_id = season.id AND p.video_id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid)))
             OR (TG_TABLE_NAME = 'video_placements' AND series.id IN ((previous->>'series_id')::uuid, (current_row->>'series_id')::uuid))
             OR (TG_TABLE_NAME = 'tv_seasons' AND season.id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid))
             OR (TG_TABLE_NAME = 'tv_episodes' AND season.id IN ((previous->>'season_id')::uuid, (current_row->>'season_id')::uuid))
             OR (TG_TABLE_NAME = 'video_placement_episode' AND season.id IN
                 (SELECT season_id FROM tv_episodes WHERE id IN ((previous->>'episode_id')::uuid, (current_row->>'episode_id')::uuid)
                  UNION SELECT episode.season_id FROM video_placement_episode link JOIN tv_episodes episode ON episode.id = link.episode_id
                  WHERE link.placement_id IN ((previous->>'placement_id')::uuid, (current_row->>'placement_id')::uuid)))
             OR (TG_TABLE_NAME = 'library_file_index' AND EXISTS (
                SELECT 1 FROM video_placements p JOIN videos v ON v.id = p.video_id
                JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id
                WHERE episode.season_id = season.id AND p.library_id = series.library_id
                AND v.hash IN (previous->>'hash', current_row->>'hash')
                AND rtrim(library.path, '/') || '/' || p.relative_path IN (previous->>'path', current_row->>'path')
             ))
            )
             ON CONFLICT (library_id, season_id) DO UPDATE SET requested_generation = catalog_intro_runs.requested_generation + 1, due_at = clock_timestamp();
             RETURN NULL;
            END $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE FUNCTION catalog_dirty_outro_seasons() RETURNS trigger
                LANGUAGE plpgsql
                AS $$
            DECLARE previous JSONB; current_row JSONB; old_library UUID; new_library UUID;
            BEGIN
             IF TG_OP <> 'INSERT' THEN previous := to_jsonb(OLD); END IF;
             IF TG_OP <> 'DELETE' THEN current_row := to_jsonb(NEW); END IF;
             IF TG_TABLE_NAME = 'library_file_index' AND TG_OP = 'UPDATE' AND
               (previous->>'hash', previous->>'path', previous->>'available', previous->>'library_id') IS NOT DISTINCT FROM
               (current_row->>'hash', current_row->>'path', current_row->>'available', current_row->>'library_id') THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'video_placements' AND
               (previous->>'library_id', previous->>'series_id', previous->>'video_id', previous->>'relative_path') IS NOT DISTINCT FROM
               (current_row->>'library_id', current_row->>'series_id', current_row->>'video_id', current_row->>'relative_path') THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'tv_episodes' AND
               (previous->>'series_id', previous->>'season_id', previous->>'episode_number', previous->>'retired') IS NOT DISTINCT FROM
               (current_row->>'series_id', current_row->>'season_id', current_row->>'episode_number', current_row->>'retired') THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'tv_seasons' AND
               (previous->>'series_id', previous->>'season_number') IS NOT DISTINCT FROM (current_row->>'series_id', current_row->>'season_number') THEN RETURN NULL; END IF;
             IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'videos' AND
               (previous->>'hash', previous->'probe') IS NOT DISTINCT FROM
               (current_row->>'hash', current_row->'probe') THEN RETURN NULL; END IF;
             IF TG_TABLE_NAME = 'libraries' THEN
               IF OLD.path IS NOT DISTINCT FROM NEW.path THEN RETURN NULL; END IF;
               old_library := NEW.id; new_library := NEW.id;
             ELSIF TG_TABLE_NAME IN ('video_placements', 'library_file_index') THEN
               old_library := (previous->>'library_id')::uuid; new_library := (current_row->>'library_id')::uuid;
             ELSIF TG_TABLE_NAME = 'video_placement_episode' THEN
               SELECT library_id INTO old_library FROM video_placements WHERE id = (previous->>'placement_id')::uuid;
               SELECT library_id INTO new_library FROM video_placements WHERE id = (current_row->>'placement_id')::uuid;
             ELSIF TG_TABLE_NAME IN ('tv_episodes','tv_seasons') THEN
               SELECT library_id INTO old_library FROM tv_series WHERE id = (previous->>'series_id')::uuid;
               SELECT library_id INTO new_library FROM tv_series WHERE id = (current_row->>'series_id')::uuid;
             END IF;
             INSERT INTO catalog_outro_runs (library_id, season_id)
             SELECT series.library_id, season.id FROM tv_seasons season JOIN tv_series series ON series.id = season.series_id
             JOIN libraries library ON library.id = series.library_id
             WHERE library.type = 'tv_show' AND (TG_TABLE_NAME = 'videos' OR series.library_id IN (old_library, new_library)) AND (
             TG_TABLE_NAME = 'libraries'
             OR (TG_TABLE_NAME = 'videos' AND EXISTS (SELECT 1 FROM video_placements p JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id WHERE episode.season_id = season.id AND p.video_id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid)))
             OR (TG_TABLE_NAME = 'video_placements' AND series.id IN ((previous->>'series_id')::uuid, (current_row->>'series_id')::uuid))
             OR (TG_TABLE_NAME = 'tv_seasons' AND season.id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid))
             OR (TG_TABLE_NAME = 'tv_episodes' AND season.id IN ((previous->>'season_id')::uuid, (current_row->>'season_id')::uuid))
             OR (TG_TABLE_NAME = 'video_placement_episode' AND season.id IN
                 (SELECT season_id FROM tv_episodes WHERE id IN ((previous->>'episode_id')::uuid, (current_row->>'episode_id')::uuid)
                  UNION SELECT episode.season_id FROM video_placement_episode link JOIN tv_episodes episode ON episode.id = link.episode_id
                  WHERE link.placement_id IN ((previous->>'placement_id')::uuid, (current_row->>'placement_id')::uuid)))
             OR (TG_TABLE_NAME = 'library_file_index' AND EXISTS (
                SELECT 1 FROM video_placements p JOIN videos v ON v.id = p.video_id
                JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id
                WHERE episode.season_id = season.id AND p.library_id = series.library_id
                AND v.hash IN (previous->>'hash', current_row->>'hash')
                AND rtrim(library.path, '/') || '/' || p.relative_path IN (previous->>'path', current_row->>'path')
             ))
            )
             ON CONFLICT (library_id, season_id) DO UPDATE SET requested_generation = catalog_outro_runs.requested_generation + 1, due_at = clock_timestamp();
             RETURN NULL;
            END $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_libraries(route text, row_data jsonb) RETURNS TABLE(scope_id text)
                LANGUAGE plpgsql STABLE
                AS $$
            BEGIN
                CASE route
                WHEN 'library' THEN RETURN QUERY SELECT row_data->>'library_id';
                WHEN 'library-self' THEN RETURN QUERY SELECT row_data->>'id';
                WHEN 'album' THEN RETURN QUERY SELECT a.library_id::text FROM albums a WHERE a.id = nullif(row_data->>'album_id','')::uuid;
                WHEN 'song' THEN RETURN QUERY SELECT a.library_id::text FROM songs s JOIN albums a ON a.id = s.album_id WHERE s.id = nullif(row_data->>'song_id','')::uuid;
                WHEN 'movie' THEN RETURN QUERY SELECT m.library_id::text FROM movies m WHERE m.id = nullif(row_data->>'movie_id','')::uuid;
                WHEN 'artist' THEN RETURN QUERY
                    SELECT a.library_id::text FROM artist_album aa JOIN albums a ON a.id=aa.album_id WHERE aa.artist_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT a.library_id::text FROM artist_song ar JOIN songs s ON s.id=ar.song_id JOIN albums a ON a.id=s.album_id WHERE ar.artist_id = nullif(row_data->>'id','')::uuid;
                WHEN 'genre' THEN RETURN QUERY
                    SELECT a.library_id::text FROM genre_album ga JOIN albums a ON a.id=ga.album_id WHERE ga.genre_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT a.library_id::text FROM genre_song gs JOIN songs s ON s.id=gs.song_id JOIN albums a ON a.id=s.album_id WHERE gs.genre_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT m.library_id::text FROM genre_movie gm JOIN movies m ON m.id=gm.movie_id WHERE gm.genre_id = nullif(row_data->>'id','')::uuid;
                WHEN 'collection' THEN RETURN QUERY SELECT m.library_id::text FROM movies m WHERE m.tmdb_collection_id=nullif(row_data->>'tmdb_collection_id','')::integer;
                WHEN 'video' THEN RETURN QUERY SELECT m.library_id::text FROM movie_video mv JOIN movies m ON m.id=mv.movie_id WHERE mv.video_id = nullif(row_data->>'id','')::uuid;
                WHEN 'image' THEN RETURN QUERY
                    SELECT a.library_id::text FROM albums a WHERE a.id = nullif(row_data->>'album_id','')::uuid OR a.cover_image_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT q.scope_id FROM query_live_libraries('artist',jsonb_build_object('id',row_data->>'artist_id')) q
                    UNION SELECT q.scope_id FROM artists ar CROSS JOIN LATERAL query_live_libraries('artist',jsonb_build_object('id',ar.id)) q WHERE ar.cover_image_id = nullif(row_data->>'id','')::uuid;
                WHEN 'disc-backup' THEN RETURN QUERY SELECT b.library_id::text FROM library_disc_backups b WHERE b.id = nullif(row_data->>'disc_backup_id','')::uuid;
                ELSE NULL;
                END CASE;
            END;
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_entity_libraries(entity_type text, entity_id text) RETURNS TABLE(scope_id text)
                LANGUAGE sql STABLE
                AS $$
                SELECT q.scope_id FROM query_live_libraries(
                    CASE entity_type WHEN 'song' THEN 'song' WHEN 'album' THEN 'album' WHEN 'artist' THEN 'artist' WHEN 'movie' THEN 'movie' WHEN 'video' THEN 'video' END,
                    jsonb_build_object('id',entity_id,'song_id',entity_id,'album_id',entity_id,'movie_id',entity_id)) q
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_recommendation_readers(source_type text, source_id text, target_type text, target_id text) RETURNS TABLE(scope_id text)
                LANGUAGE sql STABLE
                AS $$
                SELECT u.id::text FROM users u
                WHERE u.roles ?| ARRAY['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']
                   OR (EXISTS(SELECT 1 FROM query_live_entity_libraries(source_type,source_id) q JOIN user_library_access a ON a.library_id=q.scope_id::uuid WHERE a.user_id=u.id)
                   AND EXISTS(SELECT 1 FROM query_live_entity_libraries(target_type,target_id) q JOIN user_library_access a ON a.library_id=q.scope_id::uuid WHERE a.user_id=u.id))
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_capture(source_table text, row_data jsonb, families text[], routes text[]) RETURNS TABLE(family text, scope_kind text, scope_id text)
                LANGUAGE plpgsql
                AS $$
            DECLARE
                library_ids text[];
                playlist_ids text[];
                user_ids text[];
                access_token_ids uuid[] := ARRAY[]::uuid[];
                song_ids text[];
                album_ids text[];
                artist_ids text[];
                movie_ids text[];
                family_name text;
            BEGIN
                IF 'token'=ANY(routes) THEN
                    access_token_ids:=array_append(access_token_ids,nullif(row_data->>'token_id','')::uuid);
                END IF;
                IF 'refresh-token'=ANY(routes) THEN
                    access_token_ids:=array_append(access_token_ids,nullif(row_data->>'access_token_id','')::uuid);
                END IF;
                SELECT coalesce(array_agg(DISTINCT q.scope_id) FILTER (WHERE q.scope_id IS NOT NULL), ARRAY[]::text[])
                INTO library_ids FROM unnest(routes) r CROSS JOIN LATERAL query_live_libraries(r,row_data) q;
                SELECT coalesce(array_agg(DISTINCT q.id) FILTER (WHERE q.id IS NOT NULL), ARRAY[]::text[]) INTO playlist_ids
                FROM (
                    SELECT row_data->>'playlist_id' id WHERE 'playlist'=ANY(routes) OR 'image'=ANY(routes)
                    UNION SELECT row_data->>'id' WHERE 'playlist-self'=ANY(routes)
                ) q;
                SELECT coalesce(array_agg(DISTINCT q.id) FILTER (WHERE q.id IS NOT NULL), ARRAY[]::text[]) INTO user_ids
                FROM (
                    SELECT row_data->>'user_id' id WHERE 'user'=ANY(routes) OR 'recommendation'=ANY(routes)
                    UNION SELECT row_data->>'id' WHERE 'self'=ANY(routes)
                    UNION SELECT row_data->>'owner_user_id' WHERE 'transcode-owner'=ANY(routes)
                    UNION SELECT t.user_id::text FROM oauth_access_tokens t WHERE t.id=ANY(access_token_ids)
                    UNION SELECT p.user_id::text FROM playlists p WHERE p.id=ANY(playlist_ids::uuid[])
                    UNION SELECT c.user_id::text FROM playlist_collaborators c WHERE c.playlist_id=ANY(playlist_ids::uuid[])
                    UNION SELECT row_data->>'user_id' WHERE source_table='playlists'
                ) q;

                song_ids:=ARRAY[]::text[];
                album_ids:=ARRAY[]::text[];
                artist_ids:=ARRAY[]::text[];
                movie_ids:=ARRAY[]::text[];
                -- Resolve dependent owners while the old relationships are still present.
                IF cardinality(library_ids)>0 OR source_table IN ('songs','albums','artists','movies') THEN
                SELECT coalesce(array_agg(DISTINCT s.id::text), ARRAY[]::text[]) INTO song_ids FROM songs s
                WHERE (source_table='songs' AND s.id = nullif(row_data->>'id','')::uuid)
                   OR (source_table IN ('albums','artist_album','genre_album') AND s.album_id=coalesce(row_data->>'album_id',row_data->>'id')::uuid)
                   OR (source_table IN ('artist_song','genre_song','lyrics') AND s.id = nullif(row_data->>'song_id','')::uuid)
                   OR (source_table='artists' AND (EXISTS(SELECT 1 FROM artist_song ar WHERE ar.song_id=s.id AND ar.artist_id = nullif(row_data->>'id','')::uuid) OR EXISTS(SELECT 1 FROM artist_album ar WHERE ar.album_id=s.album_id AND ar.artist_id = nullif(row_data->>'id','')::uuid)))
                   OR (source_table='genres' AND (EXISTS(SELECT 1 FROM genre_song g WHERE g.song_id=s.id AND g.genre_id = nullif(row_data->>'id','')::uuid) OR EXISTS(SELECT 1 FROM genre_album g WHERE g.album_id=s.album_id AND g.genre_id = nullif(row_data->>'id','')::uuid)))
                   OR (source_table='images' AND (s.album_id = nullif(row_data->>'album_id','')::uuid OR EXISTS(SELECT 1 FROM albums a WHERE a.id=s.album_id AND a.cover_image_id = nullif(row_data->>'id','')::uuid) OR EXISTS(SELECT 1 FROM artist_song ar WHERE ar.song_id=s.id AND (ar.artist_id = nullif(row_data->>'artist_id','')::uuid OR EXISTS(SELECT 1 FROM artists a WHERE a.id=ar.artist_id AND a.cover_image_id = nullif(row_data->>'id','')::uuid))) OR EXISTS(SELECT 1 FROM artist_album ar WHERE ar.album_id=s.album_id AND (ar.artist_id = nullif(row_data->>'artist_id','')::uuid OR EXISTS(SELECT 1 FROM artists a WHERE a.id=ar.artist_id AND a.cover_image_id = nullif(row_data->>'id','')::uuid)))))
                   OR (source_table='library_file_index' AND s.path=row_data->>'path' AND EXISTS(SELECT 1 FROM albums a WHERE a.id=s.album_id AND a.library_id = nullif(row_data->>'library_id','')::uuid))
                   OR (source_table='libraries' AND EXISTS(SELECT 1 FROM albums a WHERE a.id=s.album_id AND a.library_id = nullif(row_data->>'id','')::uuid));
                IF source_table='songs' THEN song_ids:=array_append(song_ids,row_data->>'id'); END IF;
                SELECT coalesce(array_agg(DISTINCT q.id), ARRAY[]::text[]) INTO album_ids FROM (
                    SELECT s.album_id::text id FROM songs s WHERE s.id=ANY(song_ids::uuid[])
                    UNION SELECT row_data->>'id' WHERE source_table='albums'
                    UNION SELECT row_data->>'album_id' WHERE source_table IN ('songs','artist_album','genre_album','images') AND row_data->>'album_id' IS NOT NULL
                ) q;
                SELECT coalesce(array_agg(DISTINCT q.id), ARRAY[]::text[]) INTO artist_ids FROM (
                    SELECT ar.artist_id::text id FROM artist_song ar WHERE ar.song_id=ANY(song_ids::uuid[])
                    UNION SELECT ar.artist_id::text FROM artist_album ar WHERE ar.album_id=ANY(album_ids::uuid[])
                    UNION SELECT row_data->>'id' WHERE source_table='artists'
                    UNION SELECT row_data->>'artist_id' WHERE source_table IN ('artist_song','artist_album','images') AND row_data->>'artist_id' IS NOT NULL
                ) q;
                SELECT coalesce(array_agg(DISTINCT m.id::text), ARRAY[]::text[]) INTO movie_ids FROM movies m
                WHERE (source_table='movies' AND m.id = nullif(row_data->>'id','')::uuid)
                   OR (source_table IN ('movie_video','genre_movie') AND m.id = nullif(row_data->>'movie_id','')::uuid)
                   OR (source_table='videos' AND EXISTS(SELECT 1 FROM movie_video mv WHERE mv.movie_id=m.id AND mv.video_id = nullif(row_data->>'id','')::uuid))
                   OR (source_table='movie_collections' AND m.tmdb_collection_id=nullif(row_data->>'tmdb_collection_id','')::integer)
                   OR (source_table='genres' AND EXISTS(SELECT 1 FROM genre_movie gm WHERE gm.movie_id=m.id AND gm.genre_id = nullif(row_data->>'id','')::uuid))
                   OR (source_table='libraries' AND m.library_id = nullif(row_data->>'id','')::uuid);
                IF source_table='movies' THEN movie_ids:=array_append(movie_ids,row_data->>'id'); END IF;

                END IF;

                FOREACH family_name IN ARRAY families LOOP
                    IF family_name LIKE 'admin-%' THEN
                        RETURN QUERY SELECT family_name,'admin'::text,'*'::text;
                    ELSIF source_table='library_file_index'
                        AND cardinality(song_ids)=0 AND cardinality(album_ids)=0
                        AND cardinality(artist_ids)=0 AND cardinality(movie_ids)=0 THEN
                        RETURN QUERY SELECT DISTINCT family_name,q.kind,q.id FROM (
                            SELECT 'user' kind,unnest(user_ids) id
                            UNION SELECT 'library',unnest(library_ids) WHERE family_name IN ('catalog','libraries','lyrics')
                            UNION SELECT 'playlist',unnest(playlist_ids) WHERE family_name IN ('catalog','playlists')
                            UNION SELECT 'global','*' WHERE 'public'=ANY(routes)
                        ) q WHERE q.id IS NOT NULL;
                    ELSE
                        RETURN QUERY SELECT DISTINCT family_name,q.kind,q.id FROM (
                            SELECT 'user' kind,unnest(user_ids) id
                            UNION SELECT 'library',unnest(library_ids) WHERE family_name IN ('catalog','libraries','lyrics')
                            UNION SELECT 'playlist',unnest(playlist_ids) WHERE family_name IN ('catalog','playlists')
                            UNION SELECT 'global','*' WHERE 'public'=ANY(routes)
                            UNION SELECT 'user',a.user_id::text FROM media_activities a WHERE family_name='activity' AND (a.song_id=ANY(song_ids::uuid[]) OR a.album_id=ANY(album_ids::uuid[]) OR a.artist_id=ANY(artist_ids::uuid[]) OR a.movie_id=ANY(movie_ids::uuid[]))
                            UNION SELECT 'user',l.user_id::text FROM song_loves l WHERE family_name='activity' AND l.song_id=ANY(song_ids::uuid[])
                            UNION SELECT 'user',l.user_id::text FROM album_loves l WHERE family_name='activity' AND l.album_id=ANY(album_ids::uuid[])
                            UNION SELECT 'user',l.user_id::text FROM artist_loves l WHERE family_name='activity' AND l.artist_id=ANY(artist_ids::uuid[])
                            UNION SELECT 'user',l.user_id::text FROM movie_loves l WHERE family_name='activity' AND l.movie_id=ANY(movie_ids::uuid[])
                            UNION SELECT 'playlist',ps.playlist_id::text FROM playlist_song ps WHERE family_name='playlists' AND ps.song_id=ANY(song_ids::uuid[])
                            UNION SELECT 'user',p.user_id::text FROM playlists p JOIN playlist_song ps ON ps.playlist_id=p.id WHERE family_name='playlists' AND ps.song_id=ANY(song_ids::uuid[])
                            UNION SELECT 'user',c.user_id::text FROM playlist_collaborators c JOIN playlist_song ps ON ps.playlist_id=c.playlist_id WHERE family_name='playlists' AND ps.song_id=ANY(song_ids::uuid[])
                            UNION SELECT 'user',r.user_id::text FROM recommendations r WHERE family_name='recommendations' AND r.user_id IS NOT NULL AND (
                                (r.source_type='song' AND r.source_id=ANY(song_ids)) OR (r.target_type='song' AND r.target_id=ANY(song_ids))
                                OR (r.source_type='album' AND r.source_id=ANY(album_ids)) OR (r.target_type='album' AND r.target_id=ANY(album_ids))
                                OR (r.source_type='artist' AND r.source_id=ANY(artist_ids)) OR (r.target_type='artist' AND r.target_id=ANY(artist_ids))
                                OR (r.source_type='movie' AND r.source_id=ANY(movie_ids)) OR (r.target_type='movie' AND r.target_id=ANY(movie_ids)))
                            UNION SELECT 'user',a.user_id::text FROM media_activities a WHERE family_name='recommendations' AND a.song_id=ANY(song_ids::uuid[])
                            UNION SELECT 'user',reader.scope_id FROM recommendations r CROSS JOIN LATERAL query_live_recommendation_readers(r.source_type,r.source_id,r.target_type,r.target_id) reader WHERE family_name='recommendations' AND r.user_id IS NULL AND (
                                (r.source_type='song' AND r.source_id=ANY(song_ids)) OR (r.target_type='song' AND r.target_id=ANY(song_ids))
                                OR (r.source_type='album' AND r.source_id=ANY(album_ids)) OR (r.target_type='album' AND r.target_id=ANY(album_ids))
                                OR (r.source_type='artist' AND r.source_id=ANY(artist_ids)) OR (r.target_type='artist' AND r.target_id=ANY(artist_ids))
                                OR (r.source_type='movie' AND r.source_id=ANY(movie_ids)) OR (r.target_type='movie' AND r.target_id=ANY(movie_ids)))
                            UNION SELECT 'user',reader.scope_id FROM query_live_recommendation_readers(row_data->>'source_type',row_data->>'source_id',row_data->>'target_type',row_data->>'target_id') reader WHERE family_name='recommendations' AND source_table='recommendations' AND row_data->>'user_id' IS NULL
                            UNION SELECT 'user',u.id::text FROM users u WHERE family_name='recommendations' AND source_table IN ('recommendation_jobs','system_settings') AND row_data->>'user_id' IS NULL
                                AND (u.roles ?| ARRAY['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] OR EXISTS(SELECT 1 FROM user_library_access a WHERE a.user_id=u.id) OR EXISTS(SELECT 1 FROM recommendations r WHERE r.user_id=u.id))
                        ) q WHERE q.id IS NOT NULL;
                    END IF;
                END LOOP;
            END;
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_capture_row() RETURNS trigger
                LANGUAGE plpgsql
                AS $$
            DECLARE
                old_data jsonb;
                new_data jsonb;
                relevant text[] := TG_ARGV[0]::text[];
            BEGIN
                IF TG_OP<>'INSERT' THEN old_data:=to_jsonb(OLD); END IF;
                IF TG_OP<>'DELETE' THEN new_data:=to_jsonb(NEW); END IF;
                IF TG_OP='UPDATE' AND NOT EXISTS (SELECT 1 FROM unnest(relevant) c WHERE old_data->c IS DISTINCT FROM new_data->c) THEN
                    IF TG_TABLE_NAME='users' AND ((old_data->>'totp_secret_ciphertext' IS NULL) IS DISTINCT FROM (new_data->>'totp_secret_ciphertext' IS NULL)) THEN
                        INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                        SELECT DISTINCT 'account','user',principal
                        FROM (VALUES (old_data->>'id'),(new_data->>'id')) recipients(principal)
                        WHERE principal IS NOT NULL;
                    END IF;
                    RETURN NEW;
                END IF;
                INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                SELECT DISTINCT resolved.family,resolved.scope_kind,resolved.scope_id
                FROM (SELECT old_data row_data WHERE old_data IS NOT NULL UNION SELECT new_data WHERE new_data IS NOT NULL) images
                CROSS JOIN LATERAL query_live_capture(TG_TABLE_NAME,images.row_data,TG_ARGV[1]::text[],TG_ARGV[2]::text[]) resolved;
                IF TG_OP='DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END;
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_capture_users_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS $_$
            DECLARE
                principal text;
                family_name text;
                query_text text;
            BEGIN
                IF TG_OP='UPDATE' THEN
                    query_text := 'WITH old_values AS (SELECT (SELECT jsonb_object_agg(k,to_jsonb(o)->k) FROM unnest($1) k) value FROM query_old_rows o), new_values AS (SELECT (SELECT jsonb_object_agg(k,to_jsonb(n)->k) FROM unnest($1) k) value FROM query_new_rows n), changed AS ((SELECT value FROM old_values EXCEPT SELECT value FROM new_values) UNION (SELECT value FROM new_values EXCEPT SELECT value FROM old_values)) SELECT DISTINCT value->>''user_id'' FROM changed';
                ELSIF TG_OP='INSERT' THEN
                    query_text := 'SELECT DISTINCT user_id::text FROM query_new_rows';
                ELSE
                    query_text := 'SELECT DISTINCT user_id::text FROM query_old_rows';
                END IF;
                FOR principal IN EXECUTE query_text USING TG_ARGV[0]::text[] LOOP
                    IF principal IS NOT NULL THEN
                        FOREACH family_name IN ARRAY TG_ARGV[1]::text[] LOOP
                            INSERT INTO query_change_inbox(family,scope_kind,scope_id) VALUES(family_name,'user',principal);
                        END LOOP;
                    END IF;
                END LOOP;
                RETURN NULL;
            END;
            $_$
            SQL);
    }

    private function createTriggers(): void
    {
        $this->addSql('CREATE TRIGGER intro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON library_file_index FOR EACH ROW EXECUTE FUNCTION catalog_dirty_intro_seasons()');
        $this->addSql('CREATE TRIGGER intro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON tv_episodes FOR EACH ROW EXECUTE FUNCTION catalog_dirty_intro_seasons()');
        $this->addSql('CREATE TRIGGER intro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON tv_seasons FOR EACH ROW EXECUTE FUNCTION catalog_dirty_intro_seasons()');
        $this->addSql('CREATE TRIGGER intro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON video_placement_episode FOR EACH ROW EXECUTE FUNCTION catalog_dirty_intro_seasons()');
        $this->addSql('CREATE TRIGGER intro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON video_placements FOR EACH ROW EXECUTE FUNCTION catalog_dirty_intro_seasons()');
        $this->addSql('CREATE TRIGGER intro_analysis_opt_in AFTER UPDATE OF intro_analysis_enabled, path ON libraries FOR EACH ROW EXECUTE FUNCTION catalog_dirty_intro_seasons()');
        $this->addSql('CREATE TRIGGER intro_analysis_source AFTER UPDATE OF hash, probe ON videos FOR EACH ROW EXECUTE FUNCTION catalog_dirty_intro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON library_file_index FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON tv_episodes FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON tv_seasons FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON video_placement_episode FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON video_placements FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_path AFTER UPDATE OF path ON libraries FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_source AFTER UPDATE OF hash, probe ON videos FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');

        foreach (self::ROW_CAPTURES as $table => $capture) {
            $arguments = self::captureArguments($capture);
            $this->addSql("CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION query_live_capture_row({$arguments})");
            $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION query_live_capture_row({$arguments})");
        }
        foreach (self::USER_CAPTURES as $table => $capture) {
            $arguments = self::captureArguments($capture);
            foreach ([
                'insert' => 'NEW TABLE AS query_new_rows',
                'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
                'delete' => 'OLD TABLE AS query_old_rows',
            ] as $event => $rows) {
                $this->addSql(sprintf(
                    'CREATE TRIGGER query_capture_%s AFTER %s ON %s REFERENCING %s FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement(%s)',
                    $event,
                    strtoupper($event),
                    $table,
                    $rows,
                    $arguments,
                ));
            }
        }
    }

    private function seedScheduledJobs(): void
    {
        $this->addSql(
            <<<'SQL'
                WITH sampled_clock AS MATERIALIZED (SELECT clock_timestamp() AS now)
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT id, translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), name, expression, 'messenger', command, 'active',
                    description, parameters, now, now,
                    date_bin(period, now - start, TIMESTAMPTZ '2000-01-01 00:00:00+00') + period + start,
                    now, 0
                FROM json_to_recordset(CAST(:jobs AS json)) AS job (
                    id uuid, name text, expression text, command text, description text,
                    parameters json, period interval, start interval
                ) CROSS JOIN sampled_clock
                SQL,
            ['jobs' => json_encode(array_values(self::SCHEDULED_JOBS), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)],
        );
    }

    /** @param array{columns: string, families: string, routes: string} $capture */
    private static function captureArguments(array $capture): string
    {
        return "'{{$capture['columns']}}', '{{$capture['families']}}', '{{$capture['routes']}}'";
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The initial application schema cannot be downgraded. Resetting a database requires explicit approval for that target and a separate manual reset.');
    }
}
