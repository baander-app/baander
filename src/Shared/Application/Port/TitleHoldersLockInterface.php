<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Locks the members' rows that their writers lock before a title: a party with the title in its queue, a
 * playlist or a collection that lists it, a download of it. Such a writer holds entries of several titles and
 * then adds another one, whose foreign-key check waits for the title. A deletion that held the title first
 * would wait for one of those entries meanwhile.
 *
 * Found by this interface's tag. No writer holds rows of two implementations.
 */
#[AutoconfigureTag]
interface TitleHoldersLockInterface
{
    /** Requires the open transaction that deletes the titles, before it locks their rows. */
    public function lockHolders(DeletedTitles $titles): void;
}
