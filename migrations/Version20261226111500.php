<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226111500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the ratings that members give songs, albums and artists';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE song_ratings (
                song_id uuid NOT NULL,
                user_id uuid NOT NULL,
                rating smallint NOT NULL,
                rated_at timestamptz NOT NULL,
                CONSTRAINT song_ratings_pkey PRIMARY KEY (song_id, user_id),
                CONSTRAINT chk_song_ratings_rating CHECK (rating BETWEEN 1 AND 5),
                CONSTRAINT fk_song_ratings_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE,
                CONSTRAINT fk_song_ratings_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_song_ratings_user_id_song_id ON song_ratings (user_id, song_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE album_ratings (
                album_id uuid NOT NULL,
                user_id uuid NOT NULL,
                rating smallint NOT NULL,
                rated_at timestamptz NOT NULL,
                CONSTRAINT album_ratings_pkey PRIMARY KEY (album_id, user_id),
                CONSTRAINT chk_album_ratings_rating CHECK (rating BETWEEN 1 AND 5),
                CONSTRAINT fk_album_ratings_album_id FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE,
                CONSTRAINT fk_album_ratings_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_album_ratings_user_id_rating_rated_at_album_id ON album_ratings (user_id, rating, rated_at, album_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE artist_ratings (
                artist_id uuid NOT NULL,
                user_id uuid NOT NULL,
                rating smallint NOT NULL,
                rated_at timestamptz NOT NULL,
                CONSTRAINT artist_ratings_pkey PRIMARY KEY (artist_id, user_id),
                CONSTRAINT chk_artist_ratings_rating CHECK (rating BETWEEN 1 AND 5),
                CONSTRAINT fk_artist_ratings_artist_id FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE CASCADE,
                CONSTRAINT fk_artist_ratings_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_artist_ratings_user_id_artist_id ON artist_ratings (user_id, artist_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE artist_ratings');
        $this->addSql('DROP TABLE album_ratings');
        $this->addSql('DROP TABLE song_ratings');
    }
}
