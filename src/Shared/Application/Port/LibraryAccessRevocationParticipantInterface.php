<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A context that holds work for a member in a library, such as an offline download, and stops
 * that work when the member's access to the library is revoked. Library calls every
 * implementation, found by this interface's tag, so Library never names the context.
 *
 * Library calls each one inside the transaction that deletes the membership, after the delete and
 * before the commit, so a participant that fails rolls the revocation back. A participant locks
 * its own rows after the caller's write and only writes its own rows: it pushes nothing to live
 * connections and dispatches no event whose listeners do.
 */
#[AutoconfigureTag]
interface LibraryAccessRevocationParticipantInterface
{
    /** Requires the open transaction that removed the member's access to the library. */
    public function libraryAccessRevoked(Uuid $userId, Uuid $libraryId): void;
}
