<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A context that keeps titles of a library and deletes them in short steps when the library goes, so that
 * neither the members who have rows of a title nor the other requests of the web worker wait for all of them.
 * Library calls every implementation, found by this interface's tag, so Library never names the context.
 *
 * Library calls a step again when another transaction was in its way, and deletes what is left with the library itself, so a step only
 * deletes rows and dispatches nothing.
 */
#[AutoconfigureTag]
interface LibraryDeletionParticipantInterface
{
    /**
     * Locks some titles of the library with all that goes with them. Requires an open transaction of
     * DeletionTransaction that holds no row: a step locks what its writers lock before a title, then the titles in
     * ID order, which is the order of every writer that holds several, and only then members' rows.
     *
     * @param int $most of the titles that members have rows of, such as songs for albums; Library asks for fewer when a step takes long
     *
     * @return (\Closure(): void)|null deletes them in the same transaction; null when the library has none left
     */
    public function lockSome(Uuid $libraryId, int $most): ?\Closure;
}
