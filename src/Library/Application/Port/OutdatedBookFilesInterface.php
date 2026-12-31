<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Says which files of a library of books an import has to read again although they did not change. The context that owns the books implements it. */
interface OutdatedBookFilesInterface
{
    /** @return list<string> the paths of files that were read by older rules */
    public function paths(Uuid $libraryId): array;
}
