<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

/** Row locks a statement takes at once: one table, or several whose order the statement does not fix. */
final readonly class LockStep
{
    /**
     * @param string $source the write that takes the locks, such as `DELETE users`; one source has one order within an installation
     * @param non-empty-array<string, LockMode> $locks by table
     * @param array<string, list<string>> $after the tables whose rows are always locked before those of a table
     */
    public function __construct(public string $source, public array $locks, public bool $waits = true, public array $after = [])
    {
    }
}
