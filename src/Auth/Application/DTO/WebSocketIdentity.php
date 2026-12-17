<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

/**
 * Who a WebSocket connection acts for, taken from the access token its ticket was issued to.
 * A first-party token acts with the user's full authority and carries no scopes; a delegated
 * token reaches only what its scopes cover, on the socket as over HTTP.
 */
final readonly class WebSocketIdentity
{
    /** @param list<string> $scopes the scopes a delegated token was granted; empty for a first-party token */
    public function __construct(
        public string $userId,
        public string $accessTokenId,
        public bool $firstParty,
        public array $scopes,
    ) {}
}
