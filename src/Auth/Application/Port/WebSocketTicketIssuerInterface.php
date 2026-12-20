<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\WebSocketIdentity;
use App\Auth\Application\DTO\WebSocketTicket;

interface WebSocketTicketIssuerInterface
{
    /** A ticket that opens one connection acting for the identity, with its authority. */
    public function issue(WebSocketIdentity $identity, string $origin): WebSocketTicket;

    /**
     * A ticket for a paired companion's dedicated channel, acting as its paired account but
     * limited to the companion scope. Credential validation belongs to the caller.
     */
    public function issueForCompanion(string $userId, string $companionId, string $origin): WebSocketTicket;
}
