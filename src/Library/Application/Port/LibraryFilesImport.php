<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

/** What an import did with the files of a message. */
final readonly class LibraryFilesImport
{
    /**
     * @param list<string>                             $importedPaths the files whose titles are committed
     * @param list<array{path: string, error: string}> $failures
     * @param bool                                     $held          whether a delete with files stopped the import; the files not imported have to wait for it
     */
    public function __construct(
        public array $importedPaths,
        public array $failures = [],
        public bool $held = false,
    ) {
    }
}
