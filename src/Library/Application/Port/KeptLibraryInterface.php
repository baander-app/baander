<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * What a scan asks of a library whose files the server gets itself, in place of walking its folder.
 * The context that gets the files implements it.
 */
interface KeptLibraryInterface
{
    /**
     * Arranges that the library looks for new titles, such as by making each of its feeds due, and
     * returns without waiting for them.
     *
     * The caller holds the library's scan claim, which nobody renews meanwhile. A return completes
     * the scan and sets its time; an exception fails it. No transaction is open.
     */
    public function lookForNewTitles(Uuid $libraryId): void;
}
