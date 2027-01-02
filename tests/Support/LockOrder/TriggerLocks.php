<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

/**
 * The rows each trigger function of the schema locks, in its order. An entry with a table after the function
 * holds for the trigger on that table. SchemaLocks refuses a trigger whose function is missing here.
 */
final class TriggerLocks
{
    /** @var array<string, array<string, LockMode>> */
    public const array BY_FUNCTION = [
        // The run is inserted, or updated on a conflict, and then its foreign keys are checked.
        'catalog_dirty_intro_seasons_of_rows' => [
            'catalog_intro_runs' => LockMode::NoKeyUpdate,
            'libraries' => LockMode::KeyShare,
            'tv_seasons' => LockMode::KeyShare,
        ],
        'catalog_dirty_intro_seasons' => [
            'catalog_intro_runs' => LockMode::NoKeyUpdate,
            'libraries' => LockMode::KeyShare,
            'tv_seasons' => LockMode::KeyShare,
        ],
        // Turning the analysis of a library off also deletes the windows of its runs.
        'catalog_dirty_intro_seasons libraries' => [
            'catalog_intro_runs' => LockMode::NoKeyUpdate,
            'catalog_intro_windows' => LockMode::Update,
            'libraries' => LockMode::KeyShare,
            'tv_seasons' => LockMode::KeyShare,
        ],
        'catalog_dirty_outro_seasons_of_rows' => [
            'catalog_outro_runs' => LockMode::NoKeyUpdate,
            'libraries' => LockMode::KeyShare,
            'tv_seasons' => LockMode::KeyShare,
        ],
        'catalog_dirty_outro_seasons' => [
            'catalog_outro_runs' => LockMode::NoKeyUpdate,
            'libraries' => LockMode::KeyShare,
            'tv_seasons' => LockMode::KeyShare,
        ],
        // These insert into query_change_inbox, which has no parent.
        'query_live_capture_files_statement' => [],
        'query_live_capture_row' => [],
        'query_live_capture_songs_statement' => [],
        'query_live_capture_statement' => [],
        'query_live_capture_users_statement' => [],
    ];

    /**
     * The columns an UPDATE has to change before the function locks anything, by function and table. The function
     * compares them itself, so its trigger does not name them.
     *
     * @var array<string, list<string>>
     */
    public const array CHANGES = [
        'catalog_dirty_intro_seasons_of_rows library_file_index' => ['hash', 'path', 'available', 'library_id'],
        'catalog_dirty_intro_seasons_of_rows tv_episodes' => ['series_id', 'season_id', 'retired'],
        'catalog_dirty_intro_seasons_of_rows tv_seasons' => ['series_id'],
        'catalog_dirty_intro_seasons_of_rows video_placements' => ['library_id', 'series_id', 'video_id', 'relative_path'],
        'catalog_dirty_outro_seasons_of_rows library_file_index' => ['hash', 'path', 'available', 'library_id'],
        'catalog_dirty_outro_seasons_of_rows tv_episodes' => ['series_id', 'season_id', 'episode_number', 'retired'],
        'catalog_dirty_outro_seasons_of_rows tv_seasons' => ['series_id', 'season_number'],
        'catalog_dirty_outro_seasons_of_rows video_placements' => ['library_id', 'series_id', 'video_id', 'relative_path'],
    ];
}
