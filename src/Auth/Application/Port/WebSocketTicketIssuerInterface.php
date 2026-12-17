<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\WebSocketIdentity;
use App\Auth\Application\DTO\WebSocketTicket;

interface WebSocketTicketIssuerInterface
{
    /** A ticket that opens one connection acting for the identity, with its authority. */
    public function issue(WebSocketIdentity $identity, string $origin): WebSocketTicket;
}
