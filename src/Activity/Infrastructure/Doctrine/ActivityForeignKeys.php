<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

final class ActivityForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_watched_marks_user_id', 'watched_marks', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_watched_marks_episode_id', 'watched_marks', 'episode_id', 'tv_episodes', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_watched_marks_movie_id', 'watched_marks', 'movie_id', 'movies', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_resume_positions_user_id', 'resume_positions', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_resume_positions_video_id', 'resume_positions', 'video_id', 'videos', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_resume_positions_origin_placement_id', 'resume_positions', 'origin_placement_id', 'video_placements', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_resume_positions_origin_episode_id', 'resume_positions', 'origin_episode_id', 'tv_episodes', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_resume_positions_origin_movie_id', 'resume_positions', 'origin_movie_id', 'movies', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_series_viewing_progress_user_id', 'series_viewing_progress', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_series_viewing_progress_series_id', 'series_viewing_progress', 'series_id', 'tv_series', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_series_viewing_progress_completed_episode_id', 'series_viewing_progress', 'completed_episode_id', 'tv_episodes', 'id', 'SET NULL');
        yield new ForeignKeyDeclaration('fk_saved_play_queues_user_id', 'saved_play_queues', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_song_loves_song_id', 'song_loves', 'song_id', 'songs', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_song_loves_user_id', 'song_loves', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_album_loves_album_id', 'album_loves', 'album_id', 'albums', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_album_loves_user_id', 'album_loves', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_artist_loves_artist_id', 'artist_loves', 'artist_id', 'artists', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_artist_loves_user_id', 'artist_loves', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_movie_loves_movie_id', 'movie_loves', 'movie_id', 'movies', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_movie_loves_user_id', 'movie_loves', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_publication_loves_publication_id', 'publication_loves', 'publication_id', 'publications', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_publication_loves_user_id', 'publication_loves', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_loves_book_id', 'book_loves', 'book_id', 'books', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_book_loves_user_id', 'book_loves', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_song_ratings_song_id', 'song_ratings', 'song_id', 'songs', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_song_ratings_user_id', 'song_ratings', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_album_ratings_album_id', 'album_ratings', 'album_id', 'albums', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_album_ratings_user_id', 'album_ratings', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_artist_ratings_artist_id', 'artist_ratings', 'artist_id', 'artists', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_artist_ratings_user_id', 'artist_ratings', 'user_id', 'users', 'id', 'CASCADE');
    }
}
