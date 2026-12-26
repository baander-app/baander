<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\LogViewer\LogQuery;

final class LogIndex
{
    /** Record bytes per block, as a share of the budget: indexed, a record takes about four times its bytes, so a block is about a sixteenth. */
    private const int BLOCK_SHARE = 64;
    /** Record bytes per spill transaction, as a share of the disk budget: the margin holds its pages and the WAL it grows. */
    private const int SPILL_SHARE = 256;
    /** What a record appended in a transaction of its own adds to the WAL besides its text: a page or more of each index. */
    private const int APPEND_WAL_BYTES = 65536;
    /** The share of a byte budget kept free: room is made for a block at a time, not for a record at a time. */
    private const int MARGIN_SHARE = 16;
    /** Bounds one reclamation pass, so a store far over a lowered budget shrinks over several cycles. */
    private const int MAX_EVICTIONS = 4;
    private const int MAX_VACUUM_PAGES = 4096;
    private const int EXPIRY_BATCH = 2048;
    /**
     * Fewer bytes than a store takes for a byte of a log file. Measured: 4.3 for JSON records of
     * stack traces, whose text repeats most, and 8 to 14 for ordinary records of 1 KB to 75 bytes.
     */
    private const int BYTES_PER_FILE_BYTE = 4;

    private \SQLite3 $db;
    private RecordBlocks $blocks;
    /** In-memory record tier; records reach the disk store through the collector's spill, plus the durable source rows. */
    private ?\SQLite3 $hot = null;
    private ?RecordBlocks $hotBlocks = null;
    private int $hotSchemaBytes = 0;
    private bool $hotBudgetLifted = false;
    /** Set from the start of a spill at seven eighths of the tier's budget until it reaches three quarters. */
    private bool $spilling = false;
    private int $retentionRetryAfter = 0;
    /** Bytes appended since the store's files were last measured; null forces the measurement. */
    private ?int $unmeasuredBytes = null;
    /** @var array<string,array<string,mixed>>|null the decoded source rows by ID; a writable index is their only writer, so they are read once */
    private ?array $sourceRows = null;
    /** @var array<string,bool> sources whose oldest retained record may have changed since their row was written */
    private array $movedBoundaries = [];

    /** @param int $finalCollectionHeadroomBytes how far past the in-memory budget a retiring container's final collection may write */
    public function __construct(private readonly string $path, private readonly bool $readOnly = false, private readonly int $maxStorageBytes = 1073741824, private readonly int $memoryRetentionBytes = 0, private readonly int $finalCollectionHeadroomBytes = 67108864)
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
            // Debian builds SQLite to overwrite every freed page with zeros, which writes a
            // dropped block out once more; FAST overwrites only within pages written anyway.
            $this->db->exec('PRAGMA secure_delete=FAST');
            // The WAL counts towards the budget: a small one checkpoints before SQLite's 1000 pages.
            $walPages = min(1000, 1 + intdiv($maxStorageBytes, self::MARGIN_SHARE * 8192));
            $this->db->exec('PRAGMA wal_autocheckpoint='.$walPages);
        }
        $this->blocks = new RecordBlocks($this->db, intdiv($maxStorageBytes, self::BLOCK_SHARE));
        if (!$readOnly) {
            $this->createSchema($this->db);
            $this->blocks->createSchema();
            $this->blocks->adoptUnsplit(self::MARGIN_SHARE);
            if ($this->memoryRetentionBytes > 0 && $this->path !== ':memory:') {
                $this->openTier();
            }
        }
    }

    private function openTier(): void
    {
        $this->hot = new \SQLite3(':memory:', SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $this->hot->enableExceptions(true);
        $this->hot->busyTimeout(3000);
        $this->createSchema($this->hot);
        // A spill moves one of the tier's blocks per transaction.
        $this->hotBlocks = new RecordBlocks($this->hot, $this->spillBytes());
        $this->hotBlocks->createSchema();
        $this->createTierSchema($this->hot);
        // Record IDs are digests, so a spill touches the pages of their index at random; a cache
        // that holds them writes each once per transaction.
        $this->db->exec('PRAGMA cache_size=-32768');
        // The tier numbers its records on from the last spilled one, so the newest spilled record
        // carries the highest in-memory sequence on the disk store across restarts.
        $this->hot->exec("INSERT INTO sqlite_sequence(name,seq) VALUES ('logs',".$this->spilledThrough().')');
        // Records that are read again get new sequences, so a cursor pinned to an earlier tier's
        // sequences would skip them: a generation of this tier's own refuses it.
        $this->hot->exec("UPDATE metadata SET value=".random_int(1, 1 << 52)." WHERE name='retention_generation'");
        $this->hotSchemaBytes = $this->hotUsedBytes();
        $this->seedTierSources();
    }

    /** Record bytes one spill transaction moves, and a block of the tier holds. */
    private function spillBytes(): int
    {
        return min(intdiv($this->memoryRetentionBytes, self::BLOCK_SHARE), max(intdiv($this->maxStorageBytes, self::SPILL_SHARE), intdiv($this->memoryRetentionBytes, 4 * self::BLOCK_SHARE)));
    }

    /** The highest in-memory sequence among the spilled records. */
    private function spilledThrough(): int
    {
        $last = $this->db->querySingle("SELECT value FROM metadata WHERE name='spilled_through'");
        if (null === $last) {
            $last = (int) $this->db->querySingle('SELECT COALESCE(MAX(hot_seq),0) FROM logs');
            $this->db->exec("INSERT INTO metadata VALUES ('spilled_through',$last)");
        }

        return $last;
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
                CREATE INDEX IF NOT EXISTS logs_channel ON logs(channel);");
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
        $previous = $this->sourceRows()[$source['id']] ?? null;
        $defaults = ['name' => $source['id'], 'node' => null, 'service' => null, 'kind' => 'file', 'format' => 'raw', 'size' => 0, 'status' => 'catching-up', 'lastCollectedAt' => null, 'retainedFrom' => null, 'issues' => []];
        // Deletions move the boundary here, so a collector's earlier copy of the row does not set it back.
        if (isset($previous['retainedFrom'])) {
            unset($source['retainedFrom']);
        }
        // The stored row's key order comes first, so an unchanged source compares identical.
        $source = array_replace($previous ?? [], $source) + $defaults;
        if ($source === $previous) {
            return;
        }
        $this->writeSource($source);
        // Source rows stay durable on the disk store; the tier's row carries only the checkpoint until the spill.
        if ($this->hot !== null && $previous === null) {
            $this->execute("INSERT OR IGNORE INTO sources(id,payload) VALUES (:id,'{}')", ['id' => $source['id']], $this->hot);
        }
    }

    /** @param array<string, mixed> $source */
    private function writeSource(array $source): void
    {
        $id = $source['id'];
        $this->execute('INSERT INTO sources(id,payload) VALUES (:id,:payload) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload', ['id' => $id, 'payload' => json_encode($source, JSON_THROW_ON_ERROR)]);
        $known = isset($this->sourceRows()[$id]);
        $this->sourceRows[$id] = $source;
        if (!$known) {
            ksort($this->sourceRows, SORT_STRING);
        }
    }

    /**
     * Source rows without the whole-index channel scan or coverage rollup the collectors never read.
     * @return array<string,array<string,mixed>> the decoded rows by source ID, in ID order
     */
    public function sourceRows(): array
    {
        if ($this->sourceRows !== null) {
            return $this->sourceRows;
        }
        $rows = [];
        $result = $this->db->query('SELECT id,payload FROM sources ORDER BY id');
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[$row['id']] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        }
        if (!$this->readOnly) {
            $this->sourceRows = $rows;
        }

        return $rows;
    }

    /**
     * Drops the rows of sources that can deliver nothing more, once their last attempt is older
     * than the cut-off and neither store retains a record of theirs. A row holds the source's
     * checkpoint, so the caller names only sources that no longer exist: one that came back
     * without it would be read again from its start.
     * @param list<string> $ids
     */
    public function forgetSources(array $ids, string $before): void
    {
        $before = self::timestamp($before);
        $rows = $this->sourceRows();
        $expired = array_filter($ids, function (string $id) use ($rows, $before): bool {
            $attempted = $rows[$id]['lastAttemptAt'] ?? null;

            return (!is_string($attempted) || self::timestamp($attempted) < $before) && $this->oldestRecord($id) === null;
        });
        if ($expired === []) {
            return;
        }
        $parameters = ['ids' => json_encode(array_values($expired), JSON_THROW_ON_ERROR)];
        foreach ($this->hot === null ? [$this->db] : [$this->db, $this->hot] as $store) {
            $this->execute('DELETE FROM sources WHERE id IN (SELECT value FROM json_each(:ids))', $parameters, $store);
        }
        $forgotten = array_fill_keys($expired, true);
        $this->sourceRows = array_diff_key($rows, $forgotten);
        $this->movedBoundaries = array_diff_key($this->movedBoundaries, $forgotten);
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

    /** @return list<array<string, mixed>> */
    public function sourceItems(): array
    {
        return array_values($this->sourceRows());
    }

    /**
     * A retiring container's final collection is the last read of a tail that vanishes with it, so
     * it writes past the in-memory budget by up to a fixed headroom, and the next cycles spill the
     * overshoot. The headroom is also what bounds the overshoot of retirements that follow one
     * another while the disk store is over its budget and nothing can spill.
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
        if ($this->overBudget()) {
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
            $this->insertRecord($this->db, $this->blocks, $parameters);
            if ($checkpoint !== null) {
                $this->execute('UPDATE sources SET checkpoint=:checkpoint WHERE id=:id', ['id' => $sourceId, 'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR)]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->db->exec('ROLLBACK');
            $this->blocks->reload();
            throw $exception;
        }
        if ($this->unmeasuredBytes !== null) {
            $this->unmeasuredBytes += self::APPEND_WAL_BYTES + RecordBlocks::recordBytes($parameters);
        }
        if ($this->overBudget()) {
            $this->pruneToSize($this->maxStorageBytes);
        }
        return $id;
    }

    /**
     * Whether the store is past its budget or short of the margin that keeps it there. The files
     * are measured once per share of the margin instead of for every record.
     */
    private function overBudget(): bool
    {
        if ($this->path === ':memory:' || ($this->unmeasuredBytes !== null && $this->unmeasuredBytes < intdiv($this->maxStorageBytes, self::SPILL_SHARE))) {
            return false;
        }
        $this->unmeasuredBytes = $this->storageBytes() > $this->maxStorageBytes ? null : 0;

        return !$this->hasRoom($this->maxStorageBytes);
    }

    private function hasRoom(int $bytes): bool
    {
        return $this->storageBytes() <= $bytes && $this->freeBytes($bytes) >= intdiv($bytes, self::MARGIN_SHARE);
    }

    /** What the store can still take in: the budget less the pages in use, the WAL and the shared-memory file. */
    private function freeBytes(int $bytes): int
    {
        return $bytes - self::usedBytes($this->db) - self::fileBytes($this->path.'-wal') - self::fileBytes($this->path.'-shm');
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $checkpoint
     */
    private function appendHot(string $sourceId, string $generation, int $sequence, array $record, ?array $checkpoint): string
    {
        // The spill is the tier's drain, and it waits while the disk store is over its budget.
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
                $sequenceInTier = $this->insertRecord($this->hot, $this->hotBlocks, $parameters);
                if ($sequenceInTier !== null) {
                    $this->execute('INSERT INTO record_checkpoints(seq,source_id,checkpoint) VALUES (:seq,:source,:checkpoint)', ['seq' => $sequenceInTier, 'source' => $sourceId, 'checkpoint' => $encoded], $this->hot);
                }
            }
            if ($encoded !== null) {
                $this->execute('UPDATE sources SET checkpoint=:checkpoint WHERE id=:id', ['id' => $sourceId, 'checkpoint' => $encoded], $this->hot);
            }
            $this->hot->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->hot->exec('ROLLBACK');
            $this->hotBlocks->reload();
            throw $exception;
        }
        $retainedFrom = $this->sourceRows()[$sourceId]['retainedFrom'] ?? null;
        if ($retainedFrom === null || $parameters['timestamp'] < $retainedFrom) {
            $this->movedBoundaries[$sourceId] = true;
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

    /**
     * @param array<string, mixed> $parameters
     * @return int|null the record's sequence, or null when the store already holds it
     */
    private function insertRecord(\SQLite3 $db, RecordBlocks $blocks, array $parameters): ?int
    {
        $columns = implode(',', array_keys($parameters));
        $values = ':' . implode(',:', array_keys($parameters));
        $this->execute("INSERT OR IGNORE INTO logs ($columns) VALUES ($values)", $parameters, $db);
        if ($db->changes() !== 1) {
            return null;
        }
        $sequence = $db->lastInsertRowID();
        $blocks->add($sequence, $parameters);

        return $sequence;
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
        $page = $this->scanTier($this->db, $this->blocks, $query, $snapshot['highWater'], 'seq', 'seq', $cursor === null ? null : ['timestamp' => $cursor['timestamp'], 'seq' => $cursor['seq']]);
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
        $coldHigh = max($hotHigh, $this->spilledThrough());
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
                $pages['hot'] = $this->scanTier($this->hot, $this->hotBlocks, $query, $snapshot['hot']['high'], 'seq', 'id', $position);
            } finally {
                $this->hot->exec('COMMIT');
            }
        }
        // The disk store is never marked exhausted: a spill can land records inside the walk's
        // remaining window at any time, and the merged position is what keeps them findable.
        $this->db->exec('BEGIN');
        try {
            $pages['cold'] = $this->scanTier($this->db, $this->blocks, $query, $snapshot['cold']['high'], 'hot_seq', 'id', $position);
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
    private function scanTier(\SQLite3 $db, RecordBlocks $blocks, LogQuery $query, int $high, string $pin, string $order, ?array $position): array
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
                $params[$property] = self::timestamp($query->$property);
            }
        }
        // FTS is only a candidate accelerator; retained strings remain the authority.
        if (mb_strlen($query->search, 'UTF-8') >= 3 && preg_match('/^[\p{L}\p{N} ]+$/uD', $query->search) === 1) {
            $where[] = $blocks->candidates(':literal');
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

    /** The form in which records store their timestamp, so that both compare as strings. */
    private static function timestamp(string $time): string
    {
        return (new \DateTimeImmutable($time))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    public function prune(string $before): int
    {
        $before = self::timestamp($before);
        $deleted = 0;
        // The disk prune throws while its byte budget cannot be reclaimed; the tier's time
        // retention does not wait on it.
        try {
            $deleted = $this->pruneTier($this->db, $this->blocks, $before);
        } finally {
            if ($this->hot !== null) {
                $deleted += $this->pruneTier($this->hot, $this->hotBlocks, $before);
            }
            $this->syncRetentionBoundaries($before);
        }

        return $deleted;
    }

    private function pruneTier(\SQLite3 $db, RecordBlocks $blocks, string $before): int
    {
        $deleted = 0;
        for ($batch = 0; $batch < 1024; ++$batch) {
            $count = $this->deleteRecords($db, $blocks, 'seq IN (SELECT seq FROM logs WHERE timestamp < :before ORDER BY timestamp,seq LIMIT ' . self::EXPIRY_BATCH . ')', ['before' => $before]);
            $deleted += $count;
            if ($db === $this->db && $this->path !== ':memory:' && $this->storageBytes() > $this->maxStorageBytes) {
                $this->pruneToSize($this->maxStorageBytes);
            }
            if ($count < self::EXPIRY_BATCH) {
                break;
            }
        }

        return $deleted;
    }

    /**
     * Deletes the records the condition selects and drops the blocks that leaves empty. Every open
     * cursor expires with the retention generation; the sources that lost records are remembered
     * for syncRetentionBoundaries().
     * @param array<string, mixed> $parameters
     */
    private function deleteRecords(\SQLite3 $db, RecordBlocks $blocks, string $condition, array $parameters): int
    {
        $sources = [];
        $result = $this->execute("SELECT DISTINCT source_id FROM logs WHERE $condition", $parameters, $db);
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $sources[$row[0]] = true;
        }
        $result->finalize();
        if ($sources === []) {
            return 0;
        }
        $db->exec('BEGIN IMMEDIATE');
        try {
            $this->execute("DELETE FROM logs WHERE $condition", $parameters, $db);
            $count = $db->changes();
            $blocks->dropEmpty();
            $db->exec("UPDATE metadata SET value=value+1 WHERE name='retention_generation'");
            $db->exec('COMMIT');
        } catch (\Throwable $exception) {
            $db->exec('ROLLBACK');
            $blocks->reload();
            throw $exception;
        }
        $this->movedBoundaries += $sources;

        return $count;
    }

    /** Includes the database, full-text index, WAL and shared-memory files for disk indexes. */
    public function storageBytes(): int
    {
        if ($this->path === ':memory:') {
            return (int) $this->db->querySingle('SELECT COALESCE(SUM(length(CAST(message AS BLOB)) + length(CAST(raw AS BLOB)) + length(CAST(context AS BLOB)) + length(CAST(extra AS BLOB)) + length(CAST(id AS BLOB))),0) FROM logs');
        }

        return self::fileBytes($this->path) + self::fileBytes($this->path.'-wal') + self::fileBytes($this->path.'-shm');
    }

    private static function fileBytes(string $path): int
    {
        clearstatcache(true, $path);

        return is_file($path) ? (int) filesize($path) : 0;
    }

    /** The byte budget this index enforces on its own storage, whatever a caller passes to pruneToSize. */
    public function maxStorageBytes(): int
    {
        return $this->maxStorageBytes;
    }

    /** How much of the log files both stores can hold at most; the newest record always fits. */
    public function fileCapacity(): int
    {
        return max(LogNormalizer::MAX_RECORD_BYTES, intdiv($this->maxStorageBytes + $this->memoryRetentionBytes, self::BYTES_PER_FILE_BYTE));
    }

    /**
     * Makes room once the store is past its budget or short of a sixteenth of it, by dropping
     * whole blocks, oldest first. Their pages stay in the file for the records that follow; it is
     * vacuumed only while the file itself is past the budget. Each block dropped makes room for a
     * block of new records, so what retention writes stays in proportion to what arrives.
     * A reader that holds the WAL pauses reclamation, and collection fails once the budget is full.
     */
    public function pruneToSize(int $bytes): int
    {
        if ($bytes < 0) {
            throw new InvalidInputException('Retention byte budget cannot be negative.');
        }
        $deleted = 0;
        if ($this->path === ':memory:') {
            while ($this->storageBytes() > $bytes && 0 < ($count = $this->dropOldestBlock())) {
                $deleted += $count;
            }
            $this->syncRetentionBoundaries();

            return $deleted;
        }
        if ($this->hasRoom($bytes)) {
            return 0;
        }
        // An active reader must pause collection rather than hold every source behind a busy wait.
        $this->db->busyTimeout(0);
        try {
            $this->truncateWal();
            for ($pass = 0; $pass < self::MAX_EVICTIONS && $this->freeBytes($bytes) < intdiv($bytes, self::MARGIN_SHARE); ++$pass) {
                $count = $this->dropOldestBlock();
                if ($count === 0) {
                    break;
                }
                $deleted += $count;
                $this->truncateWal();
            }
            if ($this->storageBytes() > $bytes) {
                $this->db->exec('PRAGMA incremental_vacuum('.self::MAX_VACUUM_PAGES.')');
                $this->truncateWal();
            }
        } catch (LogStorageLimitException $refusal) {
            if ($this->storageBytes() > $bytes) {
                $this->retentionRetryAfter = hrtime(true) + 1000000000;
                throw $refusal;
            }
        } finally {
            $this->db->busyTimeout(3000);
            $this->syncRetentionBoundaries();
        }
        if ($this->storageBytes() > $bytes) {
            $this->retentionRetryAfter = hrtime(true) + 1000000000;
            throw new LogStorageLimitException('Log storage limit reached; ingestion is suspended until index storage can be reclaimed.');
        }

        return $deleted;
    }

    private function dropOldestBlock(): int
    {
        $block = $this->blocks->oldest();

        return $block === null ? 0 : $this->deleteRecords($this->db, $this->blocks, 'seq >= :first AND seq < :end', ['first' => $block['first'], 'end' => $block['end']]);
    }

    /**
     * Spills the tier's earliest records to the disk store once the tier is nearly full, one block
     * of them per transaction and at most $blocks in this call. The insert-time refusal applies to
     * the full budget, so a spill that waited for it would follow the refusals it should prevent:
     * it starts past seven eighths and goes on, over several calls if need be, down to three
     * quarters.
     * @return bool whether the spill has more to move
     */
    public function compact(int $blocks = PHP_INT_MAX): bool
    {
        if ($this->hot === null) {
            return false;
        }
        // Both thresholds count live pages, as the refusal does: page_count is a high-water mark,
        // and once past the budget it would spill in every cycle.
        $this->spilling = $this->spilling || $this->hotLiveBytes() > intdiv($this->memoryRetentionBytes, 8) * 7;
        try {
            for (; $this->spilling && $blocks > 0; --$blocks) {
                // A block waits for room on the disk store, and a full tier refuses records
                // meanwhile, so the disk overshoots by one block at most.
                $this->pruneToSize($this->maxStorageBytes);
                $this->spilling = $this->spillBlock() && $this->hotLiveBytes() > intdiv($this->memoryRetentionBytes, 4) * 3;
            }
        } finally {
            $this->syncRetentionBoundaries();
        }

        return $this->spilling;
    }

    /**
     * Moves the tier's first block, in arrival order: a source's records up to its last spilled
     * one all spill with it, so that record's checkpoint is the furthest the disk store can hold.
     */
    private function spillBlock(): bool
    {
        $block = $this->hotBlocks->first();
        if ($block === null) {
            return false;
        }
        $this->spill('seq < :end', ['end' => $block['end']]);

        return true;
    }

    /**
     * Moves one transaction's worth of the sources' records to the disk store, earliest arrivals
     * first and ahead of their turn: for sources that a restarted tier could not read again.
     * @param list<string> $ids
     * @return bool whether the tier may hold more of their records
     */
    public function spillSources(array $ids): bool
    {
        if ($this->hot === null || $ids === []) {
            return false;
        }
        try {
            $this->pruneToSize($this->maxStorageBytes);

            // The covering index names the records, so only their sequences are sorted, never their text.
            return $this->spill('seq IN (SELECT seq FROM record_checkpoints WHERE source_id IN (SELECT value FROM json_each(:sources)))', ['sources' => json_encode($ids, JSON_THROW_ON_ERROR)], $ids);
        } finally {
            $this->syncRetentionBoundaries();
        }
    }

    /** Whether only the in-memory tier holds some of the source's records. */
    public function inMemory(string $sourceId): bool
    {
        return $this->hot !== null && false !== $this->execute('SELECT 1 FROM record_checkpoints WHERE source_id=:source LIMIT 1', ['source' => $sourceId], $this->hot)->fetchArray(SQLITE3_NUM);
    }

    /**
     * Copies the first records the condition selects to the disk store, up to a spill's share of
     * bytes, then deletes them from the tier. The condition has to select every record of each
     * source it names, so that none is left behind the checkpoint its source takes along.
     * @param array<string, mixed> $parameters
     * @param list<string>|null $sources the only sources whose checkpoints may follow
     * @return bool whether the condition selects more records than were moved
     */
    private function spill(string $condition, array $parameters, ?array $sources = null): bool
    {
        $result = $this->execute("SELECT seq,id,source_id,generation,source_sequence,timestamp,level,channel,message,context,extra,raw,correlation_id,node,service,stream,truncated,format FROM logs WHERE $condition ORDER BY seq", $parameters, $this->hot);
        $rows = [];
        $bytes = 0;
        $more = false;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if ($sources !== null && $rows !== [] && $bytes >= $this->spillBytes()) {
                $more = true;
                break;
            }
            $rows[] = $row;
            $bytes += RecordBlocks::recordBytes($row);
        }
        $result->finalize();
        if ($rows === []) {
            return false;
        }
        $last = $rows[array_key_last($rows)]['seq'];
        $checkpoints = $this->spilledCheckpoints($last);
        if ($sources !== null) {
            $checkpoints = array_intersect_key($checkpoints, array_flip($sources));
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // The in-memory sequence rides along as the tier marker, so a walk pinned before the
            // spill still sees these records on the disk store.
            foreach ($rows as $row) {
                $record = $row;
                $record['hot_seq'] = $record['seq'];
                unset($record['seq']);
                $this->insertRecord($this->db, $this->blocks, $record);
            }
            foreach ($checkpoints as $sourceId => $checkpoint) {
                $this->execute('UPDATE sources SET checkpoint=:checkpoint WHERE id=:id', ['id' => (string) $sourceId, 'checkpoint' => $checkpoint], $this->db);
            }
            $this->db->exec("UPDATE metadata SET value=MAX(value,$last) WHERE name='spilled_through'");
            $this->db->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->db->exec('ROLLBACK');
            $this->blocks->reload();
            throw $exception;
        }
        // Records and checkpoints are durable before the copies vanish; a failure between the two
        // leaves copies the unique id ignores when the next spill copies them again.
        $this->hot->exec('BEGIN IMMEDIATE');
        try {
            $this->execute("DELETE FROM logs WHERE $condition AND seq <= :last", [...$parameters, 'last' => $last], $this->hot);
            $this->hotBlocks->dropEmpty();
            $this->hot->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->hot->exec('ROLLBACK');
            $this->hotBlocks->reload();
            throw $exception;
        }

        return $more;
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

    private function oldestRecord(string $sourceId): ?string
    {
        $oldest = null;
        foreach ($this->hot === null ? [$this->db] : [$this->db, $this->hot] as $db) {
            $row = $this->execute('SELECT MIN(timestamp) AS oldest FROM logs WHERE source_id=:source', ['source' => $sourceId], $db)->fetchArray(SQLITE3_ASSOC);
            if (isset($row['oldest']) && ($oldest === null || $row['oldest'] < $oldest)) {
                $oldest = $row['oldest'];
            }
        }

        return $oldest;
    }

    /**
     * Writes the retention boundary of every source whose oldest record may have moved. Coverage
     * reads it from the source row. A source whose records are all gone keeps the boundary it had,
     * or takes the cut-off that expired them.
     */
    private function syncRetentionBoundaries(?string $fallback = null): void
    {
        if ($this->movedBoundaries === []) {
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            foreach (array_intersect_key($this->sourceRows(), $this->movedBoundaries) as $id => $source) {
                $retainedFrom = $this->oldestRecord((string) $id) ?? $source['retainedFrom'] ?? $fallback ?? self::timestamp('now');
                if ($retainedFrom !== ($source['retainedFrom'] ?? null)) {
                    $this->writeSource(array_replace($source, ['retainedFrom' => $retainedFrom]));
                }
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->db->exec('ROLLBACK');
            $this->sourceRows = null;
            throw $exception;
        }
        $this->movedBoundaries = [];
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

    private function hotUsedBytes(): int
    {
        return self::usedBytes($this->hot);
    }

    /** The pages a delete frees stay on the freelist for reuse, so page_count alone is a high-water mark. */
    private static function usedBytes(\SQLite3 $db): int
    {
        return ((int) $db->querySingle('PRAGMA page_count') - (int) $db->querySingle('PRAGMA freelist_count')) * (int) $db->querySingle('PRAGMA page_size');
    }

    private function truncateWal(): void
    {
        $result = $this->db->query('PRAGMA wal_checkpoint(TRUNCATE)');
        $checkpoint = $result->fetchArray(SQLITE3_NUM);
        $result->finalize();
        if ($checkpoint === false || $checkpoint[0] !== 0) {
            throw new LogStorageLimitException('Log storage limit: an active reader prevents WAL reclamation; ingestion is suspended.');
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
