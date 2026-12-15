<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\LogViewer\LogQuery;

final class LogIndex
{
    private \SQLite3 $db;
    /** In-memory record tier; records reach the disk store through the retention sweep's spill, plus the durable source rows. */
    private ?\SQLite3 $hot = null;
    private int $hotSchemaBytes = 0;
    private bool $hotBudgetLifted = false;
    private bool $mergeInProgress = false;
    private int $retentionRetryAfter = 0;
    private int $deletionsSinceCompact = 0;

    /** @param int $finalCollectionHeadroomBytes how far past the in-memory budget a retiring container's final collection may write */
    public function __construct(private readonly string $path, bool $readOnly = false, private readonly int $maxStorageBytes = 1073741824, private readonly int $memoryRetentionBytes = 0, private readonly int $finalCollectionHeadroomBytes = 67108864)
    {
        $this->db = new \SQLite3($path, $readOnly ? SQLITE3_OPEN_READONLY : SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(3000);
        if (!$readOnly) {
            // An index from an older schema (row-only records, the tier's spill marker) is a derived
            // cache, so it is rebuilt fresh from the sources.
            $this->replaceStaleIndex();
            $this->db->exec('PRAGMA auto_vacuum=INCREMENTAL');
            $this->db->exec('PRAGMA journal_mode=WAL');
            $this->db->exec('PRAGMA synchronous=NORMAL');
            $this->createSchema($this->db);
            if ($this->memoryRetentionBytes > 0 && $this->path !== ':memory:') {
                $this->hot = new \SQLite3(':memory:', SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
                $this->hot->enableExceptions(true);
                $this->hot->busyTimeout(3000);
                $this->createSchema($this->hot);
                $this->createTierSchema($this->hot);
                $this->hotSchemaBytes = $this->hotUsedBytes();
                $this->seedTierSources();
            }
        }
    }

    /**
     * The tier keeps each record's checkpoint beside it, so a spill can carry the checkpoint of the
     * last record it copied. The rows leave with their records through the delete trigger,
     * whichever path deletes them. The disk store never holds this table.
     */
    private function createTierSchema(\SQLite3 $db): void
    {
        $db->exec('CREATE TABLE record_checkpoints (seq INTEGER PRIMARY KEY, source_id TEXT NOT NULL, checkpoint TEXT);
                CREATE INDEX record_checkpoints_source ON record_checkpoints(source_id,seq);
                CREATE TRIGGER record_checkpoints_delete AFTER DELETE ON logs BEGIN DELETE FROM record_checkpoints WHERE seq=old.seq; END;');
    }

    /** A restarted tier starts from the durable source rows, so the first checkpoint a session saves has a row to update. */
    private function seedTierSources(): void
    {
        $this->hot->exec('BEGIN');
        try {
            $sources = $this->db->query('SELECT id,payload,checkpoint FROM sources');
            while ($source = $sources->fetchArray(SQLITE3_ASSOC)) {
                $this->execute('INSERT INTO sources(id,payload,checkpoint) VALUES (:id,:payload,:checkpoint)', $source, $this->hot);
            }
            $this->hot->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->hot->exec('ROLLBACK');
            throw $exception;
        }
    }

    private function createSchema(\SQLite3 $db): void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS sources (id TEXT PRIMARY KEY, payload TEXT NOT NULL, checkpoint TEXT);
                CREATE TABLE IF NOT EXISTS metadata (name TEXT PRIMARY KEY, value INTEGER NOT NULL);
                INSERT OR IGNORE INTO metadata VALUES ('retention_generation', 0);
                CREATE TABLE IF NOT EXISTS logs (seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, source_id TEXT NOT NULL, generation TEXT NOT NULL, source_sequence INTEGER NOT NULL, timestamp TEXT NOT NULL, level TEXT NOT NULL, channel TEXT, message TEXT NOT NULL, context TEXT NOT NULL, extra TEXT NOT NULL, raw TEXT NOT NULL, correlation_id TEXT, node TEXT, service TEXT, stream TEXT, truncated INTEGER NOT NULL, format TEXT NOT NULL DEFAULT 'raw', hot_seq INTEGER NOT NULL DEFAULT 0, UNIQUE(source_id,generation,source_sequence));
                CREATE INDEX IF NOT EXISTS logs_time ON logs(timestamp,seq);
                CREATE INDEX IF NOT EXISTS logs_source_time ON logs(source_id,timestamp,seq);
                CREATE INDEX IF NOT EXISTS logs_channel ON logs(channel);
                CREATE VIRTUAL TABLE IF NOT EXISTS logs_fts USING fts5(message,raw,content=logs,content_rowid=seq,tokenize='trigram case_sensitive 1');
                CREATE TRIGGER IF NOT EXISTS logs_insert AFTER INSERT ON logs BEGIN INSERT INTO logs_fts(rowid,message,raw) VALUES(new.seq,new.message,new.raw); END;
                CREATE TRIGGER IF NOT EXISTS logs_delete AFTER DELETE ON logs BEGIN INSERT INTO logs_fts(logs_fts,rowid,message,raw) VALUES('delete',old.seq,old.message,old.raw); END;");
    }

    private function replaceStaleIndex(): void
    {
        $columns = [];
        $result = $this->db->query("SELECT name FROM pragma_table_info('logs')");
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = $row['name'];
        }
        if ([] === $columns || (in_array('format', $columns, true) && in_array('hot_seq', $columns, true))) {
            return;
        }
        $this->db->close();
        foreach ([$this->path, $this->path.'-wal', $this->path.'-shm'] as $file) {
            if (is_file($file) && !@unlink($file)) {
                throw new \RuntimeException('Cannot replace a stale log index: '.$file);
            }
        }
        $this->db = new \SQLite3($this->path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(3000);
    }

    public static function sourceId(string $identity): string
    {
        return hash('xxh128', $identity);
    }

    /** @param array<string, mixed> $source */
    public function upsertSource(array $source): void
    {
        if (!is_string($source['id'] ?? null) || $source['id'] === '') {
            throw new InvalidInputException('A log source requires an opaque ID.');
        }
        $previous = $this->execute('SELECT payload FROM sources WHERE id=:id', ['id' => $source['id']])->fetchArray(SQLITE3_ASSOC);
        if ($previous !== false) {
            $source += json_decode($previous['payload'], true, 512, JSON_THROW_ON_ERROR);
        }
        $source += ['name' => $source['id'], 'node' => null, 'service' => null, 'kind' => 'file', 'format' => 'raw', 'size' => 0, 'status' => 'catching-up', 'lastCollectedAt' => null, 'retainedFrom' => null, 'issues' => []];
        $payload = json_encode($source, JSON_THROW_ON_ERROR);
        $this->execute('INSERT INTO sources(id,payload) VALUES (:id,:payload) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload', ['id' => $source['id'], 'payload' => $payload]);
        // Source rows stay durable on the disk store; the mirror carries their checkpoints in memory until the spill.
        if ($this->hot !== null) {
            $this->execute('INSERT INTO sources(id,payload) VALUES (:id,:payload) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload', ['id' => $source['id'], 'payload' => $payload], $this->hot);
        }
    }

    /** @return array<string, mixed> */
    public function sources(): array
    {
        $items = $this->sourceItems();
        $channels = [];
        foreach ($this->hot === null ? [$this->db] : [$this->db, $this->hot] as $store) {
            $channelResult = $store->query("SELECT DISTINCT channel FROM logs WHERE channel IS NOT NULL AND channel <> ''");
            while ($row = $channelResult->fetchArray(SQLITE3_ASSOC)) {
                $channels[(string) $row['channel']] = true;
            }
        }
        ksort($channels);
        return ['items' => $items, 'nodes' => [], 'coverage' => $this->coverage($items), 'channels' => array_keys($channels)];
    }

    /**
     * Source rows without the whole-index channel scan or coverage rollup the collectors never read.
     * @return list<array<string, mixed>>
     */
    public function sourceItems(): array
    {
        $items = [];
        $result = $this->db->query('SELECT payload FROM sources ORDER BY id');
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $items[] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        }

        return $items;
    }

    /**
     * A retiring container's final collection is the last read of a tail that vanishes with it, so
     * it writes past the in-memory budget by up to a fixed headroom, and the next retention sweep
     * spills the overshoot. The headroom is also what bounds the overshoot of retirements that
     * follow one another while the disk store is over its budget and no sweep can spill.
     */
    public function pastMemoryBudget(\Closure $writes): void
    {
        $this->hotBudgetLifted = true;
        try {
            $writes();
        } finally {
            $this->hotBudgetLifted = false;
        }
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $checkpoint
     */
    public function append(string $sourceId, string $generation, int $sequence, array $record, ?array $checkpoint = null): string
    {
        if ($this->hot !== null) {
            return $this->appendHot($sourceId, $generation, $sequence, $record, $checkpoint);
        }
        if ($this->path !== ':memory:' && $this->storageBytes() > $this->maxStorageBytes) {
            if (hrtime(true) < $this->retentionRetryAfter) {
                throw new LogStorageLimitException('Log storage limit reached; ingestion is suspended while bounded reclamation is pending.');
            }
            $this->pruneToSize($this->maxStorageBytes);
        }
        $id = hash('xxh128', json_encode([$sourceId, $generation, $sequence], JSON_THROW_ON_ERROR));
        $record['id'] = $id;
        $record['sourceId'] = $sourceId;
        $parameters = $this->recordParameters($id, $sourceId, $generation, $sequence, $record);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->insertRecord($this->db, $parameters);
            if ($checkpoint !== null) {
                $this->execute('UPDATE sources SET checkpoint=:checkpoint WHERE id=:id', ['id' => $sourceId, 'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR)]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->db->exec('ROLLBACK');
            throw $exception;
        }
        if ($this->path !== ':memory:' && $this->storageBytes() > $this->maxStorageBytes) {
            $this->pruneToSize($this->maxStorageBytes);
        }
        return $id;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $checkpoint
     */
    private function appendHot(string $sourceId, string $generation, int $sequence, array $record, ?array $checkpoint): string
    {
        // The retention sweep's spill is the tier's only drain, and a sweep that fails before it
        // drains nothing.
        if ($this->hotLiveBytes() > $this->memoryRetentionBytes + ($this->hotBudgetLifted ? $this->finalCollectionHeadroomBytes : 0)) {
            throw new LogStorageLimitException($this->hotBudgetLifted ? 'Log storage limit reached; the final collection exceeded the in-memory headroom.' : 'Log storage limit reached; ingestion is suspended until the in-memory tier spills.');
        }
        $id = hash('xxh128', json_encode([$sourceId, $generation, $sequence], JSON_THROW_ON_ERROR));
        $record['id'] = $id;
        $record['sourceId'] = $sourceId;
        $parameters = $this->recordParameters($id, $sourceId, $generation, $sequence, $record);
        $encoded = $checkpoint === null ? null : json_encode($checkpoint, JSON_THROW_ON_ERROR);
        $this->hot->exec('BEGIN IMMEDIATE');
        try {
            // A replayed record may already be retained on the disk store; the tier holds no second
            // copy and no record checkpoint, but the source's leading checkpoint still advances.
            if (false === $this->execute('SELECT id FROM logs WHERE id=:id', ['id' => $id], $this->db)->fetchArray(SQLITE3_ASSOC)) {
                $this->insertRecord($this->hot, $parameters);
                if ($this->hot->changes() === 1) {
                    $this->execute('INSERT INTO record_checkpoints(seq,source_id,checkpoint) VALUES (:seq,:source,:checkpoint)', ['seq' => $this->hot->lastInsertRowID(), 'source' => $sourceId, 'checkpoint' => $encoded], $this->hot);
                }
            }
            if ($encoded !== null) {
                $this->execute('UPDATE sources SET checkpoint=:checkpoint WHERE id=:id', ['id' => $sourceId, 'checkpoint' => $encoded], $this->hot);
            }
            $this->hot->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->hot->exec('ROLLBACK');
            throw $exception;
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function recordParameters(string $id, string $sourceId, string $generation, int $sequence, array $record): array
    {
        $parameters = ['id' => $id, 'source_id' => $sourceId, 'generation' => $generation, 'source_sequence' => $sequence];
        foreach (['timestamp', 'level', 'channel', 'message', 'raw', 'node', 'service', 'stream', 'truncated'] as $field) {
            $parameters[$field] = $record[$field] ?? ($field === 'truncated' ? false : null);
        }
        $parameters['correlation_id'] = $record['correlationId'] ?? null;
        $parameters['context'] = json_encode($record['context'] ?? [], JSON_THROW_ON_ERROR);
        $parameters['extra'] = json_encode($record['extra'] ?? [], JSON_THROW_ON_ERROR);
        $parameters['format'] = $record['format'] ?? 'raw';

        return $parameters;
    }

    /** @param array<string, mixed> $parameters */
    private function insertRecord(\SQLite3 $db, array $parameters): void
    {
        $columns = implode(',', array_keys($parameters));
        $values = ':' . implode(',:', array_keys($parameters));
        $this->execute("INSERT OR IGNORE INTO logs ($columns) VALUES ($values)", $parameters, $db);
    }

    /** @param array<string, mixed> $checkpoint */
    public function saveCheckpoint(string $sourceId, array $checkpoint): void
    {
        $db = $this->hot ?? $this->db;
        $this->execute('UPDATE sources SET checkpoint=:checkpoint WHERE id=:id', ['id' => $sourceId, 'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR)], $db);
        if ($db->changes() !== 1) {
            throw new InvalidInputException('Cannot save a checkpoint for an unknown log source.');
        }
    }

    /** @return array<string, mixed>|null */
    public function checkpoint(string $sourceId): ?array
    {
        // The mirror's checkpoint leads the durable one between spills. A restarted tier starts
        // from the durable checkpoints, the last spilled records', so collection reads again
        // whatever had not spilled.
        if ($this->hot !== null && null !== ($checkpoint = $this->tierCheckpoint($this->hot, $sourceId))) {
            return $checkpoint;
        }

        return $this->tierCheckpoint($this->db, $sourceId);
    }

    /** @return array<string, mixed>|null */
    private function tierCheckpoint(\SQLite3 $db, string $sourceId): ?array
    {
        $row = $this->execute('SELECT checkpoint FROM sources WHERE id=:id', ['id' => $sourceId], $db)->fetchArray(SQLITE3_ASSOC);

        return $row && $row['checkpoint'] !== null ? json_decode($row['checkpoint'], true, 512, JSON_THROW_ON_ERROR) : null;
    }

    /** @return array<string, mixed> */
    public function detail(string $id): array
    {
        foreach ($this->hot === null ? [$this->db] : [$this->hot, $this->db] as $db) {
            if (null !== ($record = $this->fetchRecord($db, $id))) {
                return $record;
            }
        }
        throw new InvalidInputException('Log record is unavailable or retention expired.');
    }

    /** @return array<string, mixed>|null */
    private function fetchRecord(\SQLite3 $db, string $id): ?array
    {
        $row = $this->execute('SELECT id,source_id,timestamp,level,channel,message,context,extra,raw,correlation_id,node,service,stream,truncated,format FROM logs WHERE id=:id', ['id' => $id], $db)->fetchArray(SQLITE3_ASSOC);

        return $row ? $this->recordFromRow($row) : null;
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function recordFromRow(array $row): array
    {
        return ['id' => $row['id'], 'sourceId' => $row['source_id'], 'timestamp' => $row['timestamp'], 'level' => $row['level'], 'channel' => $row['channel'], 'message' => $row['message'], 'context' => json_decode($row['context'], true, 512, JSON_THROW_ON_ERROR), 'extra' => json_decode($row['extra'], true, 512, JSON_THROW_ON_ERROR), 'raw' => $row['raw'], 'correlationId' => $row['correlation_id'], 'node' => $row['node'], 'service' => $row['service'], 'stream' => $row['stream'], 'truncated' => (bool) $row['truncated'], 'format' => $row['format']];
    }

    /** @return array<string, mixed> */
    public function query(LogQuery $query): array
    {
        if ($this->hot === null) {
            $this->db->exec('BEGIN');
            try {
                return $this->singleTierSnapshot($query);
            } finally {
                $this->db->exec('COMMIT');
            }
        }

        return $this->tieredSnapshot($query);
    }

    /** @return array<string, mixed> */
    private function singleTierSnapshot(LogQuery $query): array
    {
        $generation = (int) $this->db->querySingle("SELECT value FROM metadata WHERE name='retention_generation'");
        $snapshot = ['highWater' => (int) $this->db->querySingle('SELECT COALESCE(MAX(seq),0) FROM logs'), 'retentionGeneration' => $generation, 'filter' => $query->fingerprint()];
        $cursor = null;
        if ($query->cursor !== null) {
            try {
                $cursor = json_decode(base64_decode($query->cursor, true) ?: '', true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new InvalidInputException('Invalid log cursor.');
            }
            if (!is_array($cursor) || !is_array($cursor['snapshot'] ?? null) || ($cursor['snapshot']['filter'] ?? null) !== $query->fingerprint() || ($cursor['snapshot']['retentionGeneration'] ?? null) !== $generation || !is_int($cursor['snapshot']['highWater'] ?? null) || !is_int($cursor['seq'] ?? null) || !is_string($cursor['timestamp'] ?? null)) {
                throw new InvalidInputException('Log cursor filters changed or retention expired.');
            }
            $snapshot = $cursor['snapshot'];
        }
        $page = $this->scanTier($this->db, $query, $snapshot['highWater'], 'seq', 'seq', $cursor === null ? null : ['timestamp' => $cursor['timestamp'], 'seq' => $cursor['seq']]);
        $coverage = $this->coverageFor($query, $page['budget']);
        return ['items' => array_column($page['entries'], 'record'), 'nextCursor' => $page['more'] && $page['lastScanned'] !== null ? base64_encode(json_encode(['snapshot' => $snapshot, 'timestamp' => $page['lastScanned']['timestamp'], 'seq' => $page['lastScanned']['seq']], JSON_THROW_ON_ERROR)) : null, 'snapshot' => $snapshot, 'coverage' => $coverage];
    }

    /** @return array<string, mixed> */
    private function tieredSnapshot(LogQuery $query): array
    {
        $hotHigh = (int) $this->hot->querySingle('SELECT COALESCE(MAX(seq),0) FROM logs');
        // A spilled record keeps the in-memory sequence it held; the disk walk's boundary is the
        // later of what has already spilled and what the snapshot's hot window covers, so records
        // spilling mid-walk stay visible and post-snapshot arrivals never appear.
        $coldHigh = max($hotHigh, (int) $this->db->querySingle('SELECT COALESCE(MAX(hot_seq),0) FROM logs'));
        $snapshot = ['filter' => $query->fingerprint(), 'hot' => ['generation' => (int) $this->hot->querySingle("SELECT value FROM metadata WHERE name='retention_generation'"), 'high' => $hotHigh], 'cold' => ['generation' => (int) $this->db->querySingle("SELECT value FROM metadata WHERE name='retention_generation'"), 'high' => $coldHigh]];
        $position = null;
        $hotDone = false;
        if ($query->cursor !== null) {
            try {
                $cursor = json_decode(base64_decode($query->cursor, true) ?: '', true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new InvalidInputException('Invalid log cursor.');
            }
            $head = $cursor['snapshot'] ?? null;
            $carried = $cursor['position'] ?? 'missing';
            if (!is_array($cursor) || !is_array($head) || ($head['filter'] ?? null) !== $query->fingerprint() || ($head['hot']['generation'] ?? null) !== $snapshot['hot']['generation'] || ($head['cold']['generation'] ?? null) !== $snapshot['cold']['generation'] || !is_int($head['hot']['high'] ?? null) || !is_int($head['cold']['high'] ?? null) || !is_bool($cursor['hotDone'] ?? null)) {
                throw new InvalidInputException('Log cursor filters changed or retention expired.');
            }
            if (is_array($carried) && is_string($carried['timestamp'] ?? null) && is_string($carried['id'] ?? null)) {
                $position = ['timestamp' => $carried['timestamp'], 'id' => $carried['id']];
            } elseif (null !== $carried) {
                throw new InvalidInputException('Invalid log cursor.');
            }
            $hotDone = $cursor['hotDone'];
            $snapshot = $head;
        }
        $pages = [];
        $budget = false;
        $more = false;
        if (!$hotDone) {
            $this->hot->exec('BEGIN');
            try {
                $pages['hot'] = $this->scanTier($this->hot, $query, $snapshot['hot']['high'], 'seq', 'id', $position);
            } finally {
                $this->hot->exec('COMMIT');
            }
        }
        // The disk store is never marked exhausted: a spill can land records inside the walk's
        // remaining window at any time, and the merged position is what keeps them findable.
        $this->db->exec('BEGIN');
        try {
            $pages['cold'] = $this->scanTier($this->db, $query, $snapshot['cold']['high'], 'hot_seq', 'id', $position);
        } finally {
            $this->db->exec('COMMIT');
        }
        foreach ($pages as $page) {
            $budget = $budget || $page['budget'];
            $more = $more || $page['more'];
        }
        // Both pages arrive ordered by timestamp and id, so one sort interleaves them; the id set
        // only guards the transient copy a spill leaves between its two transactions.
        $candidates = [];
        foreach ($pages as $tier => $page) {
            foreach ($page['entries'] as $entry) {
                $entry['tier'] = $tier;
                $candidates[] = $entry;
            }
        }
        $direction = $query->order === 'asc' ? 1 : -1;
        usort($candidates, static function (array $left, array $right) use ($direction): int {
            return $direction * ([$left['timestamp'], $left['id']] <=> [$right['timestamp'], $right['id']]);
        });
        $items = [];
        $seen = [];
        $frontier = null;
        $consumed = ['hot' => 0, 'cold' => 0];
        foreach ($candidates as $entry) {
            if (count($items) >= $query->limit) {
                $more = true;
                break;
            }
            ++$consumed[$entry['tier']];
            if (isset($seen[$entry['id']])) {
                continue;
            }
            $seen[$entry['id']] = true;
            $items[] = $entry['record'];
            $frontier = ['timestamp' => $entry['timestamp'], 'id' => $entry['id']];
        }
        if ($frontier === null) {
            // A page that spent its scan budget without one delivery advances past the rows it
            // examined: they cannot match, and re-scanning them would never move the walk.
            foreach ($pages as $page) {
                if ($page['lastScanned'] !== null) {
                    $frontier = ['timestamp' => $page['lastScanned']['timestamp'], 'id' => $page['lastScanned']['id']];
                    break;
                }
            }
        }
        $nextCursor = null;
        if ($more) {
            if (($pages['hot'] ?? null) !== null && !$pages['hot']['more'] && $consumed['hot'] === count($pages['hot']['entries'])) {
                // Nothing can enter the in-memory tier's window after the snapshot, and its scan
                // ended with every entry consumed: later pages skip it instead of re-probing an
                // exhausted range. A truncated tail stays resumable through the merged position.
                $hotDone = true;
            }
            $nextCursor = base64_encode(json_encode(['snapshot' => $snapshot, 'position' => $frontier, 'hotDone' => $hotDone], JSON_THROW_ON_ERROR));
        }
        return ['items' => $items, 'nextCursor' => $nextCursor, 'snapshot' => $snapshot, 'coverage' => $this->coverageFor($query, $budget)];
    }

    /**
     * One tier's page walk under the snapshot's membership pin. The single-tier path orders and
     * resumes by arrival sequence; the tiered walk orders and resumes by record id, which a record
     * keeps when it spills, so one merged position serves both tiers.
     * @param array{timestamp:string,seq:int}|array{timestamp:string,id:string}|null $position
     * @return array{entries:list<array{record:array<string,mixed>,timestamp:string,seq:int,id:string}>,lastScanned:array{timestamp:string,seq:int,id:string}|null,more:bool,budget:bool}
     */
    private function scanTier(\SQLite3 $db, LogQuery $query, int $high, string $pin, string $order, ?array $position): array
    {
        $where = [$pin . ' <= :high'];
        $params = ['high' => $high];
        foreach (['sources' => 'source_id', 'levels' => 'level', 'channels' => 'channel'] as $property => $column) {
            if ($query->$property !== []) {
                $placeholders = [];
                foreach ($query->$property as $key => $value) {
                    $name = $property . $key;
                    $params[$name] = $value;
                    $placeholders[] = ':' . $name;
                }
                $where[] = $column . ' IN (' . implode(',', $placeholders) . ')';
            }
        }
        if ($query->correlationId !== null) {
            $where[] = 'correlation_id=:correlationId';
            $params['correlationId'] = $query->correlationId;
        }
        foreach (['since' => '>=', 'until' => '<='] as $property => $operator) {
            if ($query->$property !== null) {
                $where[] = 'timestamp ' . $operator . ' :' . $property;
                $params[$property] = (new \DateTimeImmutable($query->$property))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
            }
        }
        // FTS is only a candidate accelerator; retained strings remain the authority.
        if (mb_strlen($query->search, 'UTF-8') >= 3 && preg_match('/^[\p{L}\p{N} ]+$/uD', $query->search) === 1) {
            $where[] = 'seq IN (SELECT rowid FROM logs_fts WHERE logs_fts MATCH :literal)';
            $params['literal'] = '"' . str_replace('"', '""', $query->search) . '"';
        }
        if ($position !== null) {
            $operator = $query->order === 'asc' ? '>' : '<';
            if ('id' === $order) {
                $where[] = "(timestamp,id) $operator (:time,:mid)";
                $params['time'] = $position['timestamp'];
                $params['mid'] = $position['id'];
            } else {
                $where[] = "(timestamp,seq) $operator (:time,:seq)";
                $params['time'] = $position['timestamp'];
                $params['seq'] = $position['seq'];
            }
        }
        $direction = $query->order === 'asc' ? 'ASC' : 'DESC';
        $result = $this->execute('SELECT seq,timestamp,id,source_id,level,channel,message,context,extra,raw,correlation_id,node,service,stream,truncated,format FROM logs WHERE ' . implode(' AND ', $where) . " ORDER BY timestamp $direction,$order $direction LIMIT 10001", $params, $db);
        $entries = [];
        $lastScanned = null;
        $scanned = 0;
        $more = false;
        $budget = false;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if ($scanned >= 10000) {
                $budget = true;
                $more = true;
                break;
            }
            $matches = $query->search === '' || str_contains($row['message'], $query->search) || str_contains($row['raw'], $query->search);
            if ($matches && count($entries) >= $query->limit) {
                $more = true;
                break;
            }
            ++$scanned;
            $lastScanned = ['timestamp' => $row['timestamp'], 'seq' => $row['seq'], 'id' => $row['id']];
            if ($matches) {
                $entries[] = ['record' => $this->recordFromRow($row), 'timestamp' => $row['timestamp'], 'seq' => $row['seq'], 'id' => $row['id']];
            }
        }

        return ['entries' => $entries, 'lastScanned' => $lastScanned, 'more' => $more, 'budget' => $budget];
    }

    /** @return array{complete:bool,issues:list<string>} */
    private function coverageFor(LogQuery $query, bool $budget): array
    {
        $selectedSources = $this->sourceItems();
        if ($query->sources !== []) {
            $selectedSources = array_values(array_filter($selectedSources, static fn(array $source): bool => in_array($source['id'], $query->sources, true)));
        }
        $coverage = $this->coverage($selectedSources);
        foreach (array_diff($query->sources, array_column($selectedSources, 'id')) as $missing) {
            $coverage['complete'] = false;
            $coverage['issues'][] = $missing . ': source unavailable';
        }
        foreach ($selectedSources as $source) {
            if ($query->since !== null && is_string($source['retainedFrom']) && strtotime($query->since) < strtotime($source['retainedFrom'])) {
                $coverage['complete'] = false;
                $coverage['issues'][] = $source['id'] . ': requested history predates retained records';
            }
        }
        if ($budget) {
            $coverage['complete'] = false;
            $coverage['issues'][] = 'Literal search scan budget reached; continue to search the remaining snapshot.';
        }

        return $coverage;
    }

    public function prune(string $before): int
    {
        $before = (new \DateTimeImmutable($before))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $deleted = 0;
        // The disk prune throws while its byte budget cannot be reclaimed; the tier's time
        // retention does not wait on it.
        try {
            $deleted = $this->pruneTier($this->db, $before);
        } finally {
            $deleted += $this->pruneHotTier($before);
        }

        return $deleted;
    }

    private function pruneHotTier(string $before): int
    {
        if ($this->hot === null) {
            return 0;
        }
        $deleted = $this->pruneTier($this->hot, $before);
        if ($deleted > 0) {
            $this->mergeHotIndex();
        }

        return $deleted;
    }

    private function pruneTier(\SQLite3 $db, string $before): int
    {
        $deleted = 0;
        for ($batch = 0; $batch < 4096; ++$batch) {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $this->execute('DELETE FROM logs WHERE seq IN (SELECT seq FROM logs WHERE timestamp < :before ORDER BY timestamp,seq LIMIT 256)', ['before' => $before], $db);
                $count = $db->changes();
                if ($count > 0) {
                    if ($db === $this->db) {
                        $this->deletionsSinceCompact += $count;
                    }
                    $this->recordRetentionBoundary($db, $before);
                }
                $db->exec('COMMIT');
            } catch (\Throwable $exception) {
                $db->exec('ROLLBACK');
                throw $exception;
            }
            $deleted += $count;
            if ($db === $this->db && $this->path !== ':memory:' && $this->storageBytes() > $this->maxStorageBytes) {
                $this->pruneToSize($this->maxStorageBytes);
            }
            if ($count < 256) {
                break;
            }
        }
        return $deleted;
    }

    /** Includes the database, full-text index, WAL and shared-memory files for disk indexes. */
    public function storageBytes(): int
    {
        if ($this->path === ':memory:') {
            return (int) $this->db->querySingle('SELECT COALESCE(SUM(length(CAST(message AS BLOB)) + length(CAST(raw AS BLOB)) + length(CAST(context AS BLOB)) + length(CAST(extra AS BLOB)) + length(CAST(id AS BLOB))),0) FROM logs');
        }
        $bytes = 0;
        foreach ([$this->path, $this->path . '-wal', $this->path . '-shm'] as $file) {
            clearstatcache(true, $file);
            if (is_file($file)) {
                $bytes += filesize($file);
            }
        }
        return $bytes;
    }

    /** The byte budget this index enforces on its own storage, whatever a caller passes to pruneToSize. */
    public function maxStorageBytes(): int
    {
        return $this->maxStorageBytes;
    }

    /** Reclaims storage in bounded passes; blocked reclamation stops ingestion explicitly. */
    public function pruneToSize(int $bytes): int
    {
        if ($bytes < 0) {
            throw new InvalidInputException('Retention byte budget cannot be negative.');
        }
        if ($this->storageBytes() <= $bytes) {
            return 0;
        }
        $deleted = 0;
        // Freed pages return to the file's end before any retained record is deleted, so a file
        // over budget from its own backlog shrinks without discarding history.
        if ($this->path !== ':memory:') {
            $this->reclaimPages();
        }
        // Full-text compaction is immediate only when the overshoot is a large share of the
        // budget; a loose budget defers it to the retention sweep's compact(), because a merge
        // pass on a live-size index costs more than a cycle's worth of deleted records.
        $urgent = ($this->storageBytes() - $bytes) * 16 >= $bytes;
        while ($this->storageBytes() > $bytes && $deleted < 256) {
            // One pass removes what the overshoot needs, not a fixed panic batch.
            $limit = min(256 - $deleted, max(1, (int) ceil(($this->storageBytes() - $bytes) / 4096)));
            $count = 0;
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                $this->db->exec('DELETE FROM logs WHERE seq IN (SELECT seq FROM logs ORDER BY timestamp,seq LIMIT '.$limit.')');
                $count = $this->db->changes();
                if ($count > 0) {
                    $this->deletionsSinceCompact += $count;
                    $this->recordRetentionBoundary($this->db, (new \DateTimeImmutable())->format(DATE_ATOM));
                }
                $this->db->exec('COMMIT');
            } catch (\Throwable $exception) {
                $this->db->exec('ROLLBACK');
                throw $exception;
            }
            $deleted += $count;
            if ($this->path !== ':memory:') {
                // Full-text pages return only through a merge, and the truncated WAL keeps its
                // high-water from holding the byte budget hostage.
                $this->reclaimPages($urgent ? 64 : 0);
            }
            if ($count === 0) {
                break;
            }
        }
        if ($this->storageBytes() > $bytes) {
            $this->retentionRetryAfter = hrtime(true) + 1000000000;
            throw new LogStorageLimitException('Log storage limit reached; ingestion is suspended until index storage can be reclaimed.');
        }

        return $deleted;
    }

    /** One retention sweep's deep reclamation: spill the in-memory tier, truncate the WAL, merge the full-text index, return freed pages. */
    public function compact(): void
    {
        if ($this->path === ':memory:') {
            return;
        }
        try {
            if ($this->hot !== null) {
                // A spill grows the disk store, so it waits while the disk is over its budget and
                // the full tier keeps refusing records: the disk overshoots by one spill at most.
                if ($this->storageBytes() <= $this->maxStorageBytes) {
                    $this->spillHot();
                }
                $this->syncRetentionBoundaries();
            }
        } finally {
            // Without deletions there are no tombstones to reclaim: SQLite's automerge already
            // consolidates insert-driven segments, so an unconditional merge only rewrites pages.
            // The count survives a reclamation that failed, so the next sweep still merges.
            $this->reclaimPages($this->deletionsSinceCompact > 0 ? 512 : 0, 1024);
            $this->deletionsSinceCompact = 0;
        }
    }

    private function spillHot(): void
    {
        // The spill measures what the insert-time refusal measures. page_count is a high-water
        // mark: once past the budget, it would spill on every sweep.
        $bytes = $this->hotLiveBytes();
        // A spill that waited for the full budget would follow the refusals it should prevent. Past
        // seven eighths a sweep spills to three quarters, so no sweep leaves more than seven
        // eighths, and up to an eighth of the budget can arrive before the next without a refusal.
        if ($bytes <= intdiv($this->memoryRetentionBytes, 8) * 7) {
            return;
        }
        $target = intdiv($this->memoryRetentionBytes, 4) * 3;
        $count = (int) $this->hot->querySingle('SELECT COUNT(*) FROM logs');
        $average = (int) ceil($bytes / max(1, $count));
        $limit = min(65536, max(1, (int) ceil(($bytes - $target) / max(1, $average))));
        // Arrival order: a source's records up to its last spilled one all spill with it, so that
        // record's checkpoint is the furthest the disk store can hold.
        $result = $this->execute('SELECT seq,id,source_id,generation,source_sequence,timestamp,level,channel,message,context,extra,raw,correlation_id,node,service,stream,truncated,format FROM logs ORDER BY seq LIMIT ' . $limit, [], $this->hot);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        if ($rows === []) {
            return;
        }
        $last = $rows[array_key_last($rows)]['seq'];
        $checkpoints = $this->spilledCheckpoints($last);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // The in-memory sequence rides along as the tier marker, so a walk pinned before the
            // spill still sees these records on the disk store.
            foreach ($rows as $row) {
                $parameters = $row;
                $parameters['hot_seq'] = $parameters['seq'];
                unset($parameters['seq']);
                $this->insertRecord($this->db, $parameters);
            }
            foreach ($checkpoints as $sourceId => $checkpoint) {
                $this->execute('UPDATE sources SET checkpoint=:checkpoint WHERE id=:id', ['id' => $sourceId, 'checkpoint' => $checkpoint], $this->db);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->db->exec('ROLLBACK');
            throw $exception;
        }
        // Records and checkpoints are durable before the copies vanish; a failure between the two
        // leaves copies the unique id ignores when the next spill copies them again.
        $this->execute('DELETE FROM logs WHERE seq <= :last', ['last' => $last], $this->hot);
        $this->mergeHotIndex();
    }

    /**
     * The checkpoint each source can carry to the disk store with a spill through $last: the one its
     * last spilled record carried while the tier keeps more of its records, and its leading one once
     * the tier keeps none.
     * @return array<string, string> checkpoints by source ID
     */
    private function spilledCheckpoints(int $last): array
    {
        $checkpoints = [];
        $sources = $this->hot->query('SELECT id,checkpoint FROM sources');
        while ($source = $sources->fetchArray(SQLITE3_ASSOC)) {
            $parameters = ['source' => $source['id'], 'last' => $last];
            $checkpoint = $source['checkpoint'];
            if (false !== $this->execute('SELECT 1 FROM record_checkpoints WHERE source_id=:source AND seq > :last LIMIT 1', $parameters, $this->hot)->fetchArray(SQLITE3_NUM)) {
                $spilled = $this->execute('SELECT checkpoint FROM record_checkpoints WHERE source_id=:source AND seq <= :last AND checkpoint IS NOT NULL ORDER BY seq DESC LIMIT 1', $parameters, $this->hot)->fetchArray(SQLITE3_ASSOC);
                $checkpoint = false === $spilled ? null : $spilled['checkpoint'];
            }
            if (is_string($checkpoint)) {
                $checkpoints[$source['id']] = $checkpoint;
            }
        }

        return $checkpoints;
    }

    /**
     * A delete leaves FTS5 tombstones in a new segment beside the postings they cancel, and only a
     * merge that writes the oldest segment drops both. A negative merge first moves every segment
     * onto one level, so its output is the oldest; automerge continues an unfinished merge as later
     * inserts flush.
     */
    private function mergeHotIndex(): void
    {
        $this->execute("INSERT INTO logs_fts(logs_fts,rank) VALUES('merge',:pages)", ['pages' => -2048], $this->hot);
    }

    private function syncRetentionBoundaries(): void
    {
        foreach ($this->sourceItems() as $source) {
            $oldest = null;
            foreach ([$this->db, $this->hot] as $db) {
                $row = $this->execute('SELECT MIN(timestamp) AS oldest FROM logs WHERE source_id=:source', ['source' => $source['id']], $db)->fetchArray(SQLITE3_ASSOC);
                if (isset($row['oldest']) && ($oldest === null || $row['oldest'] < $oldest)) {
                    $oldest = $row['oldest'];
                }
            }
            // Coverage reads the durable rows, so the boundary a tier's prune moved must arrive there.
            if ($oldest !== null && $oldest !== ($source['retainedFrom'] ?? null)) {
                $source['retainedFrom'] = $oldest;
                $this->upsertSource($source);
            }
        }
    }

    /** The in-memory tier's memory footprint: the high-water mark of the pages that hold its rows, indexes and full-text segments. */
    public function hotStorageBytes(): int
    {
        if ($this->hot === null) {
            return 0;
        }

        return (int) $this->hot->querySingle('PRAGMA page_count') * (int) $this->hot->querySingle('PRAGMA page_size');
    }

    /** The tier's records, indexes and full-text segments, without the empty schema's pages. */
    private function hotLiveBytes(): int
    {
        return $this->hotUsedBytes() - $this->hotSchemaBytes;
    }

    /** An in-memory database keeps the pages a delete frees on its freelist for reuse, so page_count never falls. */
    private function hotUsedBytes(): int
    {
        return ((int) $this->hot->querySingle('PRAGMA page_count') - (int) $this->hot->querySingle('PRAGMA freelist_count')) * (int) $this->hot->querySingle('PRAGMA page_size');
    }

    /** A checkpoint, optional merge and vacuum that fail fast rather than wait behind a reader. */
    private function reclaimPages(int $mergePages = 0, int $vacuumPages = 256): void
    {
        // An active reader must pause collection rather than hold every source behind a busy wait.
        $this->db->busyTimeout(0);
        try {
            $this->checkpointStorage();
            if ($mergePages > 0) {
                // Tombstones land in the small newest segments, so merging starts there and only
                // turns to the large segments once a pass made progress.
                $pages = $this->mergeInProgress ? $mergePages : -$mergePages;
                $before = (int) $this->db->querySingle('SELECT total_changes()');
                $this->execute("INSERT INTO logs_fts(logs_fts,rank) VALUES('merge',:pages)", ['pages' => $pages]);
                $this->mergeInProgress = (int) $this->db->querySingle('SELECT total_changes()') - $before >= 2;
            }
            $this->db->exec('PRAGMA incremental_vacuum('.$vacuumPages.')');
            $this->checkpointStorage();
        } catch (\Throwable $exception) {
            $this->retentionRetryAfter = hrtime(true) + 1000000000;
            throw $exception;
        } finally {
            $this->db->busyTimeout(3000);
        }
    }

    private function checkpointStorage(): void
    {
        $result = $this->db->query('PRAGMA wal_checkpoint(TRUNCATE)');
        $checkpoint = $result->fetchArray(SQLITE3_NUM);
        $result->finalize();
        if ($checkpoint === false || $checkpoint[0] !== 0) {
            throw new LogStorageLimitException('Log storage limit: an active reader prevents WAL reclamation; ingestion is suspended.');
        }
    }

    private function recordRetentionBoundary(\SQLite3 $db, string $fallback): void
    {
        $db->exec("UPDATE metadata SET value=value+1 WHERE name='retention_generation'");
        $sources = [];
        $result = $db->query('SELECT payload FROM sources ORDER BY id');
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $sources[] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        }
        foreach ($sources as $source) {
            $row = $this->execute('SELECT MIN(timestamp) AS oldest FROM logs WHERE source_id=:source', ['source' => $source['id']], $db)->fetchArray(SQLITE3_ASSOC);
            // A source whose records are all gone keeps its last recorded boundary; only a real
            // move rewrites the row, so a capped index does not churn every source each pass.
            $retainedFrom = $row['oldest'] ?? ($source['retainedFrom'] ?? $fallback);
            if (($source['retainedFrom'] ?? null) !== $retainedFrom) {
                $source['retainedFrom'] = $retainedFrom;
                $this->execute('INSERT INTO sources(id,payload) VALUES (:id,:payload) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload', ['id' => $source['id'], 'payload' => json_encode($source, JSON_THROW_ON_ERROR)], $db);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @return array{complete:bool,issues:list<string>}
     */
    private function coverage(array $sources): array
    {
        $issues = [];
        foreach ($sources as $source) {
            foreach ($source['issues'] as $issue) {
                $issues[] = $source['id'] . ': ' . (is_string($issue) ? $issue : json_encode($issue, JSON_THROW_ON_ERROR));
            }
            if (!in_array($source['status'], ['following', 'archived', 'ready', 'healthy'], true)) {
                $issues[] = $source['id'] . ': ' . $source['status'];
            }
        }
        return ['complete' => $issues === [], 'issues' => $issues];
    }

    /** @param array<string, mixed> $parameters */
    private function execute(string $sql, array $parameters, ?\SQLite3 $db = null): \SQLite3Result
    {
        $statement = ($db ?? $this->db)->prepare($sql);
        foreach ($parameters as $name => $value) {
            $type = $value === null ? SQLITE3_NULL : (is_int($value) || is_bool($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
            $statement->bindValue(':' . $name, $value, $type);
        }
        return $statement->execute();
    }
}
