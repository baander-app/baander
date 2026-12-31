<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\Port\Document\DocumentOutcome;
use RuntimeException;

/** Rebuilds an untrusted EPUB book into the files that PreparedBooksInterface gives to a client. */
interface BookPreparationInterface
{
    /** The folder of the prepared book in the one that prepare() gets. */
    public const string PREPARED = 'prepared';

    /**
     * @param string           $directory an empty folder for the run
     * @param callable(): bool $follow    asked several times a second; false stops the run
     *
     * @return DocumentOutcome|null null when `$follow` stopped the run; the folder is complete only when it is `Done`
     *
     * @throws RuntimeException
     */
    public function prepare(string $path, string $directory, callable $follow): ?DocumentOutcome;
}
