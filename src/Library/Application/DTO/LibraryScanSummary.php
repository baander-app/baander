<?php

declare(strict_types=1);

namespace App\Library\Application\DTO;

/** What one finished library scan found. */
final readonly class LibraryScanSummary
{
    /**
     * @param list<string> $unjudgedFolders folders that are missing, empty or cannot be read, so that known files in them kept their state
     * @param int          $pdfFilesLeftOut how many PDF files lie in a library of books, which takes EPUB files alone
     */
    public function __construct(
        public string $libraryId,
        public string $name,
        public string $slug,
        public int $filesDiscovered,
        public int $filesProcessed,
        public int $filesSkipped,
        /** Directory intents committed with their index updates, awaiting asynchronous ingestion. */
        public int $directoriesQueued,
        public array $unjudgedFolders = [],
        public int $pdfFilesLeftOut = 0,
    ) {
    }
}
