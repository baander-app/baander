<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LiveUpdates;

use App\Shared\Application\LiveUpdates\LiveChangeProjector;
use Doctrine\DBAL\Connection;

final readonly class DoctrineLiveChangeProjector implements LiveChangeProjector
{
    /**
     * PostgreSQL gets the whole transaction in one message, so its limits and its locks last for the time that
     * PostgreSQL works, whatever else the web worker does meanwhile.
     *
     * Each statement takes a snapshot of its own. The last one sees what the previous projector committed, because
     * that one let the lock go only afterwards. It reads one snapshot itself, so the rows up to the highest selected
     * id are the selected ones. A join with them becomes a nested loop on the statistics of an empty inbox.
     */
    private const string PROJECTION = <<<'SQL'
        SET LOCAL transaction_timeout = '250ms';
        SET LOCAL statement_timeout = '225ms';
        SELECT set_config('baander.projects', pg_try_advisory_xact_lock(hashtextextended('baander.query-change-projector', 0))::text, true);
        WITH selected AS MATERIALIZED (
            SELECT id, family, scope_kind, scope_id
            FROM query_change_inbox
            WHERE current_setting('baander.projects')::boolean
            ORDER BY id
            LIMIT 1000
        ), advanced AS (
            INSERT INTO query_scope_revision (family, scope_kind, scope_id, revision)
            SELECT family, scope_kind, scope_id, 1
            FROM selected
            GROUP BY family, scope_kind, scope_id
            ORDER BY family, scope_kind, scope_id
            ON CONFLICT (family, scope_kind, scope_id)
            DO UPDATE SET revision = query_scope_revision.revision + 1
            RETURNING 1
        )
        DELETE FROM query_change_inbox
        WHERE id <= (SELECT max(id) FROM selected) AND (SELECT count(*) FROM advanced) >= 0
        SQL;

    public function __construct(private Connection $connection) {}

    public function project(): int
    {
        if ($this->connection->getTransactionNestingLevel() !== 0) {
            throw new \LogicException('Live projection requires an idle connection.');
        }

        try {
            return (int) $this->connection->executeStatement(self::PROJECTION);
        } catch (\Throwable $error) {
            $this->connection->close();
            throw $error;
        }
    }
}
