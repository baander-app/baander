<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225041500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep one saved play queue per member';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE saved_play_queues (
                user_id uuid NOT NULL,
                song_ids jsonb NOT NULL,
                current_index integer NOT NULL,
                position_ms bigint NOT NULL,
                client text NOT NULL,
                saved_at timestamptz NOT NULL,
                CONSTRAINT saved_play_queues_pkey PRIMARY KEY (user_id),
                CONSTRAINT chk_saved_play_queues_song_count CHECK (jsonb_array_length(song_ids) <= 10000),
                CONSTRAINT chk_saved_play_queues_current_index CHECK (current_index >= 0 AND current_index < jsonb_array_length(song_ids)),
                CONSTRAINT chk_saved_play_queues_position_ms CHECK (position_ms >= 0),
                CONSTRAINT chk_saved_play_queues_client CHECK (char_length(client) <= 64)
            )
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY saved_play_queues
                ADD CONSTRAINT fk_saved_play_queues_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE saved_play_queues');
    }
}
