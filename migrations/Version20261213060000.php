<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add party rooms: a named room its owner starts parties in, the people it remembers from their invitations, and the room of each party.';
    }

    public function up(Schema $schema): void
    {
        // The room's foreign key and index on party_sessions take locks that every party turn
        // waits behind; the new tables are empty.
        $this->addSql("SET LOCAL lock_timeout = '2s'");

        $this->addSql(<<<'SQL'
            CREATE TABLE party_rooms (
                id uuid NOT NULL,
                public_id text NOT NULL,
                owner_user_id uuid NOT NULL,
                name text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT party_rooms_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_rooms_name CHECK (char_length(name) BETWEEN 1 AND 100)
            )
            SQL);
        // A room goes with its owner's account; the account's departure deletes the room's ended
        // parties first, which room_id alone would only detach.
        $this->addSql('ALTER TABLE party_rooms ADD CONSTRAINT fk_party_rooms_owner_user_id FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_rooms_public_id ON party_rooms USING btree (public_id)');
        $this->addSql('CREATE INDEX idx_party_rooms_owner_user_id ON party_rooms USING btree (owner_user_id)');

        // The people a room remembers, inserted and deleted but never updated. The primary key
        // leads with the room, so it also serves the room's foreign key.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_room_members (
                room_id uuid NOT NULL,
                user_id uuid NOT NULL,
                remembered_at timestamptz NOT NULL,
                CONSTRAINT party_room_members_pkey PRIMARY KEY (room_id, user_id)
            )
            SQL);
        $this->addSql('ALTER TABLE party_room_members ADD CONSTRAINT fk_party_room_members_room_id FOREIGN KEY (room_id) REFERENCES party_rooms (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE party_room_members ADD CONSTRAINT fk_party_room_members_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_party_room_members_user_id ON party_room_members USING btree (user_id)');

        // A running party outlives its room's deletion, without the room.
        $this->addSql('ALTER TABLE party_sessions ADD COLUMN room_id uuid');
        $this->addSql('ALTER TABLE party_sessions ADD CONSTRAINT fk_party_sessions_room_id FOREIGN KEY (room_id) REFERENCES party_rooms (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_party_sessions_room_id ON party_sessions USING btree (room_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // The rooms' parties stay as parties without a room, which the purge deletes 30 days after their end.
        $this->addSql('ALTER TABLE party_sessions DROP COLUMN room_id');
        $this->addSql('DROP TABLE party_room_members');
        $this->addSql('DROP TABLE party_rooms');
    }
}
