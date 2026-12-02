<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

/**
 * The JWS algorithms (`alg`) the authorization server accepts a signature in, as the
 * verifier of each kind of token lists them. The server metadata publishes these lists.
 */
interface AcceptedSigningAlgorithmsInterface
{
    /** @return list<string> The algorithms a DPoP proof may be signed with (RFC 9449) */
    public function forDpopProofs(): array;

    /** @return list<string> The algorithms a `private_key_jwt` client assertion may be signed with (RFC 7523) */
    public function forClientAssertions(): array;
}
