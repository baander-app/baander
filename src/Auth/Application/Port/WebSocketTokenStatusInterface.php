<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

interface WebSocketTokenStatusInterface
{
    /**
     * Fresh expiry only when the token is owned by this user, live and DPoP-bound, and the
     * user's access has not ended: the account is enabled and, for a guest, its expiry has not
     * passed. Ticket issue and redemption both ask this.
     */
    public function expiresAt(string $userId, string $accessTokenId): ?\DateTimeImmutable;
}
