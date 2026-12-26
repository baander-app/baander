<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The readers of a shared recommendation were found by resolving the libraries of its source and of
 * its target once per user. They are now resolved once each, and the readers of both intersected.
 */
final class Version20261226013800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Resolve the libraries of a shared recommendation once instead of once per user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_recommendation_readers(source_type text, source_id text, target_type text, target_id text) RETURNS TABLE(scope_id text)
                LANGUAGE sql STABLE
                AS $$
                SELECT u.id::text FROM users u WHERE u.roles ?| ARRAY['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']
                UNION (
                    SELECT a.user_id::text FROM query_live_entity_libraries(source_type,source_id) q JOIN user_library_access a ON a.library_id=q.scope_id::uuid
                    INTERSECT
                    SELECT a.user_id::text FROM query_live_entity_libraries(target_type,target_id) q JOIN user_library_access a ON a.library_id=q.scope_id::uuid
                )
            $$
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Nothing to restore: the function finds the same readers as the one it replaced.
    }
}
