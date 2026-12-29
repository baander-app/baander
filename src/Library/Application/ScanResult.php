<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\Message\DiscoveredFile;

final readonly class ScanResult
{
    /**
     * @param array<string, array<DiscoveredFile>> $directories     directory path => discovered files
     * @param list<string>                         $unjudgedFolders folders that are missing, empty or cannot be read, so that known files in them kept their state
     */
    public function __construct(
        public readonly int $filesDiscovered,
        public readonly int $filesProcessed,
        public readonly int $filesSkipped,
        public readonly array $directories = [],
        public readonly array $unjudgedFolders = [],
    ) {
    }

    /** @param list<string> $folders */
    public function withUnjudgedFolders(array $folders): self
    {
        return clone($this, ['unjudgedFolders' => [...$this->unjudgedFolders, ...$folders] |> array_unique(...) |> array_values(...)]);
    }
}
