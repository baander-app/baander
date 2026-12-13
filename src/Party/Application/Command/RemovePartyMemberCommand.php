<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * Takes a member out of a party, by its host or by an administrator. The member travels as the
 * public ID the caller named: the handler resolves it only after it knows the caller may remove.
 */
final readonly class RemovePartyMemberCommand
{
    /**
     * @param ?Uuid $actorUserId     the host who removes the member, or the super admin who removes them as an
     *                               administrator; null for an administrator at the console
     * @param bool  $byAdministrator whether an administrator removes the member, whose removal no host can lift; the actor
     *                               then need not host the party
     */
    public function __construct(
        public Uuid $sessionId,
        public ?Uuid $actorUserId,
        public PublicId $userPublicId,
        public bool $byAdministrator = false,
    ) {
    }
}
