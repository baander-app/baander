<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * The revoked user travels as the public ID the caller named: the handler resolves it only
 * after it knows the caller is the host.
 */
final readonly class RevokePartyInvitationCommand
{
    public function __construct(
        private Uuid $sessionId,
        private Uuid $hostUserId,
        private PublicId $userPublicId,
        private bool $unlessJoined = false,
    ) {
    }

    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getHostUserId(): Uuid { return $this->hostUserId; }
    public function getUserPublicId(): PublicId { return $this->userPublicId; }

    /** Whether a user who is a member of the party keeps their place and their invitation. */
    public function isUnlessJoined(): bool { return $this->unlessJoined; }
}
