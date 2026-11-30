<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130175100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store member-owned ordered movie collections.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE personal_movie_collections (
                id UUID NOT NULL,
                public_id TEXT NOT NULL,
                user_id UUID NOT NULL,
                name TEXT NOT NULL,
                revision INTEGER NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT uniq_personal_movie_collections_public_id UNIQUE (public_id),
                CONSTRAINT fk_personal_movie_collections_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT chk_personal_movie_collections_name_length CHECK (char_length(btrim(name)) BETWEEN 1 AND 255),
                CONSTRAINT chk_personal_movie_collections_revision CHECK (revision > 0)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_personal_movie_collections_user_id ON personal_movie_collections (user_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE personal_movie_collection_items (
                collection_id UUID NOT NULL,
                movie_id UUID NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (collection_id, movie_id),
                CONSTRAINT fk_personal_movie_collection_items_collection_id FOREIGN KEY (collection_id) REFERENCES personal_movie_collections (id) ON DELETE CASCADE,
                CONSTRAINT fk_personal_movie_collection_items_movie_id FOREIGN KEY (movie_id) REFERENCES movies (id) ON DELETE CASCADE,
                CONSTRAINT chk_personal_movie_collection_items_position CHECK (position >= 0)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_personal_movie_collection_items_collection_id_position ON personal_movie_collection_items (collection_id, position)');
        $this->addSql('CREATE INDEX idx_personal_movie_collection_items_movie_id ON personal_movie_collection_items (movie_id)');
        foreach ([
            'insert' => 'NEW TABLE AS query_new_rows',
            'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            'delete' => 'OLD TABLE AS query_old_rows',
        ] as $operation => $transition) {
            $event = strtoupper($operation);
            $this->addSql("CREATE TRIGGER query_capture_{$operation} AFTER {$event} ON personal_movie_collections REFERENCING {$transition} FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{id,public_id,user_id,name,revision}', '{catalog}', '{user}')");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE personal_movie_collection_items');
        $this->addSql('DROP TABLE personal_movie_collections');
    }
}
