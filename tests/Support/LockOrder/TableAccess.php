<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

/** One table a statement names in a way that locks rows. The schema decides what else the write locks. */
final readonly class TableAccess
{
    /**
     * @param list<string>|null $columns the columns an insert or an update sets; null when an insert names none and sets all
     * @param bool $instead whether the insert writes its only row or, with the update before it, finds a stored one
     */
    private function __construct(
        public string $verb,
        public string $table,
        public ?LockMode $mode = null,
        public ?array $columns = null,
        public bool $waits = true,
        public bool $instead = false,
    ) {
    }

    /** @param bool $waits false with SKIP LOCKED and NOWAIT, which hold rows but never wait for one */
    public static function lock(string $table, LockMode $mode, bool $waits = true): self
    {
        return new self('SELECT', $table, $mode, waits: $waits);
    }

    /** @param list<string>|null $columns */
    public static function insert(string $table, ?array $columns, bool $instead = false): self
    {
        return new self('INSERT', $table, columns: $columns, instead: $instead);
    }

    /** @param list<string> $columns */
    public static function update(string $table, array $columns): self
    {
        return new self('UPDATE', $table, columns: $columns);
    }

    public static function delete(string $table): self
    {
        return new self('DELETE', $table);
    }
}
