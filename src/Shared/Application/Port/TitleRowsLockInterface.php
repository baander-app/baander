<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Locks the members' rows below the titles in the order in which their writers lock several of them, before
 * the cascades take them in the order of their scans. Only rows that a writer reaches without the title that
 * goes need it, such as the resume position of a file that another library has too: a writer of any other row
 * holds the title first and waits there.
 *
 * Found by this interface's tag. No writer holds rows of two implementations.
 */
#[AutoconfigureTag]
interface TitleRowsLockInterface
{
    /** Requires the open transaction that deletes the titles and holds their rows FOR UPDATE. */
    public function lockRows(DeletedTitles $titles): void;
}
