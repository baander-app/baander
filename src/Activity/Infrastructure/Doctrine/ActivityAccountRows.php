<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\MemberRows;
use Doctrine\DBAL\Connection;

/** What a member played, loved, rated and watched. */
final readonly class ActivityAccountRows implements AccountDeletionPartInterface
{
    /** The tables with the column that tells a member's rows apart, which merges and deletions of titles lock in its order. */
    private const array TABLES = [
        'media_activities' => 'id',
        'song_loves' => 'song_id',
        'album_loves' => 'album_id',
        'artist_loves' => 'artist_id',
        'movie_loves' => 'movie_id',
        'publication_loves' => 'publication_id',
        'book_loves' => 'book_id',
        'song_ratings' => 'song_id',
        'album_ratings' => 'album_id',
        'artist_ratings' => 'artist_id',
        'resume_positions' => 'video_id',
        'series_viewing_progress' => 'series_id',
    ];

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockSome(Uuid $userId, int $most): ?\Closure
    {
        foreach (self::TABLES as $table => $key) {
            $delete = new MemberRows($this->connection, $table, $key)->lockSome($userId, $most);
            if ($delete !== null) {
                return $delete;
            }
        }

        return new MemberRows($this->connection, 'watched_marks', order: 'episode_id, movie_id')->lockSome($userId, $most);
    }
}
