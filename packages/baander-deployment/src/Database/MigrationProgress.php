<?php

declare(strict_types=1);

namespace Baander\Deployment\Database;

use Baander\Process\Execution\ProcessWatch;

/**
 * Tells the operator how long the migrations have run and what PostgreSQL does for them. Nothing
 * limits their time: PostgreSQL ends the statement of a killed client and then rolls the whole
 * migration back, so a limit loses the work, and the next start runs into the same limit.
 */
final readonly class MigrationProgress
{
    /** Names the migrations' session in pg_stat_activity; libpq reads it from the environment. */
    public const array SESSION = ['PGAPPNAME' => 'baander-migration'];

    public const float EVERY_SECONDS = 60.0;

    /** One row with the newest migration session, or null for it. */
    private const string SQL = <<<'SQL'
        BEGIN READ ONLY;
        SET LOCAL search_path = pg_catalog, pg_temp;
        SET LOCAL statement_timeout = '5s';
        SET LOCAL lock_timeout = '1s';
        SELECT json_build_object('session', (
            SELECT json_build_object(
                'state', s.state,
                'seconds', floor(extract(epoch FROM clock_timestamp() - s.state_change))::bigint,
                'statement', left(regexp_replace(btrim(s.query, E' \t\n'), '\s+', ' ', 'g'), 100),
                'percent', (SELECT floor(100.0 * i.blocks_done / nullif(i.blocks_total, 0)) FROM pg_stat_progress_create_index i WHERE i.pid = s.pid),
                'blocker', (
                    SELECT json_build_object(
                        'pid', b.pid,
                        'name', coalesce(nullif(b.application_name, ''), b.backend_type, 'unnamed'),
                        'seconds', floor(extract(epoch FROM clock_timestamp() - b.xact_start))::bigint,
                        'waited', (SELECT floor(extract(epoch FROM clock_timestamp() - min(l.waitstart)))::bigint FROM pg_locks l WHERE l.pid = s.pid AND NOT l.granted))
                    FROM pg_stat_activity b WHERE b.pid = ANY (pg_blocking_pids(s.pid)) ORDER BY b.xact_start NULLS LAST LIMIT 1
                ))
            FROM pg_stat_activity s
            WHERE s.application_name = 'baander-migration' AND s.datname = current_database()
            ORDER BY s.backend_start DESC LIMIT 1
        ));
        COMMIT;
        SQL;

    /**
     * @param \Closure(string): (array<string,mixed>|null) $query runs the SQL as a superuser, within seconds, and returns its JSON row
     * @param \Closure(string): void $notice takes a line for the operator
     * @param bool $rehearsal the migrations run on a copy of the database
     */
    public function __construct(private \Closure $query, private \Closure $notice, private bool $rehearsal = false) {}

    public function watch(): ProcessWatch
    {
        return new ProcessWatch($this->report(...), self::EVERY_SECONDS);
    }

    public function report(float $seconds): void
    {
        $line = ($this->rehearsal ? 'The rehearsal of the database migrations has run for ' : 'The database migrations have run for ') . self::duration($seconds) . '. ' . $this->activity();
        if ($seconds < 2 * self::EVERY_SECONDS) {
            $line .= ' They have no time limit. ' . ($this->rehearsal
                ? 'They run on a copy of the database, so an interruption changes nothing.'
                : 'Let them end: an interrupted migration is rolled back and starts from its beginning next time.');
        }
        ($this->notice)($line);
    }

    private function activity(): string
    {
        try {
            $row = ($this->query)(self::SQL);
        } catch (\Throwable) {
            $row = null;
        }
        if ($row === null) {
            return 'PostgreSQL did not say what it does.';
        }
        $session = $row['session'] ?? null;
        if ($session === null) {
            return 'They have no session in PostgreSQL at the moment.';
        }
        $since = self::duration($session['seconds'] ?? 0);
        $blocker = $session['blocker'] ?? null;

        return match (true) {
            $blocker !== null => 'For ' . self::duration($blocker['waited'] ?? 0) . ' they have waited for a lock of session ' . $blocker['pid'] . ' (' . $blocker['name']
                . '), whose transaction began ' . self::duration($blocker['seconds'] ?? 0) . ' ago. The waiting statement: ',
            $session['state'] !== 'active' => 'For ' . $since . ' PostgreSQL has waited for the migration program, which works between two statements. The last one: ',
            isset($session['percent']) => 'PostgreSQL has worked for ' . $since . ' on an index and has read ' . $session['percent'] . ' % of the table: ',
            default => 'PostgreSQL has worked for ' . $since . ' on this statement: ',
        } . '"' . $session['statement'] . '".';
    }

    public static function duration(float $seconds): string
    {
        $minutes = intdiv((int) $seconds, 60);
        if ($minutes === 0) {
            return 'less than a minute';
        }
        $parts = [];
        foreach (['hour' => intdiv($minutes, 60), 'minute' => $minutes % 60] as $unit => $count) {
            if ($count > 0) {
                $parts[] = $count . ' ' . $unit . ($count === 1 ? '' : 's');
            }
        }

        return implode(' ', $parts);
    }
}
