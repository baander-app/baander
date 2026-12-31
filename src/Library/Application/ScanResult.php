<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\Message\DiscoveredFile;

final readonly class ScanResult
{
    /**
     * @param array<string, array<DiscoveredFile>> $directories     directory path => discovered files
     * @param list<string>                         $unjudgedFolders folders that are missing, empty or cannot be read, so that known files in them kept their state
     * @param int                                  $pdfFilesLeftOut how many PDF files lie in a library of books, which takes EPUB files alone
     */
    public function __construct(
        public readonly int $filesDiscovered,
        public readonly int $filesProcessed,
        public readonly int $filesSkipped,
        public readonly array $directories = [],
        public readonly array $unjudgedFolders = [],
        public readonly int $pdfFilesLeftOut = 0,
    ) {
    }

    public function withPdfFilesLeftOut(int $count): self
    {
        return clone($this, ['pdfFilesLeftOut' => $count]);
    }

    /** @param list<string> $folders */
    public function withUnjudgedFolders(array $folders): self
    {
        return clone($this, ['unjudgedFolders' => [...$this->unjudgedFolders, ...$folders] |> array_unique(...) |> array_values(...)]);
    }
}
