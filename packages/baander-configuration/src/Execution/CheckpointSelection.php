<?php

declare(strict_types=1);

namespace Baander\Configuration\Execution;

use Baander\Configuration\Suites\SuiteFile;

/**
 * The capacity checkpoint a worker drill re-enters. `path` holds the checkpoint's hook id in the
 * suite catalog; the field keeps the name saved tooling configurations carry.
 */
final readonly class CheckpointSelection
{
    public function __construct(public string $name, public string $path) {}

    /**
     * The command that starts the checkpoint hook from the repository at $root; callers append
     * its arguments.
     *
     * @return non-empty-list<string>
     */
    public function argv(string $root): array
    {
        return SuiteFile::load()->hook($this->path)->argv($root);
    }
}
