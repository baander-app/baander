<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer;

/**
 * One store's full-text index, split by arrival into blocks of consecutive records. FTS5 cancels a
 * deleted row with tombstones that only a merge into the oldest segment drops, so retention on one
 * index rewrites all of it; a block is dropped as a table once its records are gone, which returns
 * its pages to the freelist unwritten. A posting that outlives its record matches nothing: a
 * search joins the retained records, and AUTOINCREMENT never assigns a sequence twice.
 */
final class RecordBlocks
{
    /** Stands in a record's size for its row header, identifiers and index entries. */
    private const int RECORD_OVERHEAD_BYTES = 256;

    /** A spill's postings are written as one segment instead of one per mebibyte of them, FTS5's default. */
    private const int PENDING_POSTINGS_BYTES = 8388608;
    /** The most segments FTS5 collects before it merges a level: a posting is rewritten once per sixteenfold growth of its block. */
    private const int MERGED_SEGMENTS = 16;

    private ?int $openFirst = null;
    private int $openBytes = 0;
    private bool $loaded = false;

    /** @param int $blockBytes the record bytes after which the next record opens a new block */
    public function __construct(private readonly \SQLite3 $db, private readonly int $blockBytes)
    {
    }

    public function createSchema(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS blocks (first INTEGER PRIMARY KEY, indexed INTEGER NOT NULL)');
    }

    /** @param array<string, mixed> $record */
    public static function recordBytes(array $record): int
    {
        return self::RECORD_OVERHEAD_BYTES + strlen($record['message']) + strlen($record['raw']) + strlen($record['context']) + strlen($record['extra']);
    }

    /**
     * Indexes a stored record inside the transaction that inserted it.
     * @param array<string, mixed> $record
     */
    public function add(int $sequence, array $record): void
    {
        $this->load();
        if (null === $this->openFirst || $this->openBytes >= $this->blockBytes) {
            $this->db->exec('INSERT INTO blocks(first,indexed) VALUES ('.$sequence.',1)');
            $table = self::table($sequence);
            $this->db->exec("CREATE VIRTUAL TABLE $table USING fts5(message,raw,content=logs,content_rowid=seq,columnsize=0,tokenize='trigram case_sensitive 1')");
            $this->db->exec("INSERT INTO $table($table,rank) VALUES('hashsize',".self::PENDING_POSTINGS_BYTES.')');
            $this->db->exec("INSERT INTO $table($table,rank) VALUES('automerge',".self::MERGED_SEGMENTS.')');
            $this->openFirst = $sequence;
            $this->openBytes = 0;
        }
        $statement = $this->db->prepare('INSERT INTO '.self::table($this->openFirst).'(rowid,message,raw) VALUES (:seq,:message,:raw)');
        $statement->bindValue(':seq', $sequence, SQLITE3_INTEGER);
        $statement->bindValue(':message', $record['message'], SQLITE3_TEXT);
        $statement->bindValue(':raw', $record['raw'], SQLITE3_TEXT);
        $statement->execute();
        $this->openBytes += self::recordBytes($record);
    }

    /** The open block is read from the store again: at first use, and after a rollback undid what add() assumed. */
    public function reload(): void
    {
        $this->loaded = false;
    }

    /**
     * A condition on `logs` for the records that may contain the bound literal; the caller compares
     * the retained text. The unary plus keeps the planner from looking the candidates up one by
     * one, which would sort every matching row, text included, before the first page.
     */
    public function candidates(string $parameter): string
    {
        $conditions = [];
        $matches = [];
        foreach ($this->ranges() as ['first' => $first, 'end' => $end, 'indexed' => $indexed]) {
            $table = self::table($first);
            if ($indexed) {
                $matches[] = "SELECT rowid FROM $table WHERE $table MATCH $parameter";
            } else {
                $conditions[] = "+seq >= $first AND +seq < $end";
            }
        }
        if ([] !== $matches) {
            $conditions[] = '+seq IN ('.implode(' UNION ALL ', $matches).')';
        }

        return [] === $conditions ? '0' : '('.implode(' OR ', $conditions).')';
    }

    /** @return array{first:int,end:int}|null the block that arrived first */
    public function first(): ?array
    {
        return array_first($this->ranges());
    }

    /**
     * The block to give up first. Blocks fill in arrival order, but a first catch-up reads one
     * source's whole history after another's, so the timestamp a block starts at decides.
     * @return array{first:int,end:int}|null
     */
    public function oldest(): ?array
    {
        $first = $this->db->querySingle('SELECT first FROM blocks ORDER BY (SELECT timestamp FROM logs WHERE seq >= blocks.first ORDER BY seq LIMIT 1),first LIMIT 1');

        return null === $first ? null : array_find($this->ranges(), static fn (array $range): bool => $range['first'] === $first);
    }

    /** Runs in the transaction that deleted records. */
    public function dropEmpty(): void
    {
        foreach ($this->ranges() as ['first' => $first, 'end' => $end, 'indexed' => $indexed]) {
            if (null !== $this->db->querySingle("SELECT 1 FROM logs WHERE seq >= $first AND seq < $end LIMIT 1")) {
                continue;
            }
            if ($indexed) {
                $this->db->exec('DROP TABLE '.self::table($first));
            }
            $this->db->exec('DELETE FROM blocks WHERE first='.$first);
            $this->reload();
        }
    }

    /**
     * Replaces a single full-text index over every record by blocks without one, whose records a
     * search reads instead. They leave block by block like any other, so no history is lost and
     * nothing is indexed again.
     */
    public function adoptUnsplit(int $count): void
    {
        if (null === $this->db->querySingle("SELECT 1 FROM sqlite_schema WHERE name='logs_fts'")) {
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->exec("DROP TRIGGER IF EXISTS logs_insert; DROP TRIGGER IF EXISTS logs_delete; DROP TABLE logs_fts;
                INSERT INTO blocks(first,indexed) SELECT MIN(seq),0 FROM (SELECT seq,NTILE($count) OVER (ORDER BY seq) AS block FROM logs) GROUP BY block;");
            $this->db->exec('COMMIT');
        } catch (\Throwable $exception) {
            $this->db->exec('ROLLBACK');
            throw $exception;
        }
    }

    /** @return list<array{first:int,end:int,indexed:bool}> */
    private function ranges(): array
    {
        $ranges = [];
        $result = $this->db->query('SELECT first,LEAD(first,1,'.PHP_INT_MAX.') OVER (ORDER BY first) AS end,indexed FROM blocks ORDER BY first');
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $ranges[] = ['first' => $row['first'], 'end' => $row['end'], 'indexed' => 1 === $row['indexed']];
        }

        return $ranges;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->openFirst = $this->db->querySingle('SELECT MAX(first) FROM blocks WHERE indexed=1');
        $this->openBytes = null === $this->openFirst ? 0 : (int) $this->db->querySingle('SELECT COALESCE(SUM('.self::RECORD_OVERHEAD_BYTES.'+octet_length(message)+octet_length(raw)+octet_length(context)+octet_length(extra)),0) FROM logs WHERE seq >= '.$this->openFirst);
        $this->loaded = true;
    }

    private static function table(int $first): string
    {
        return 'logs_fts_'.$first;
    }
}
