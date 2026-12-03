<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\AccessTokenClaims;

/**
 * The key that signs Baander's access tokens and recognizes the tokens it signed.
 *
 * The key fixes the algorithm. A JWT that names another algorithm is not one of this key's
 * tokens, whatever key material made its signature.
 */
interface AccessTokenSigningKeyInterface
{
    /**
     * The claims as a JWT of type `at+jwt` (RFC 9068), valid from now and signed with this key.
     */
    public function sign(AccessTokenClaims $claims): string;

    /**
     * The keys a third party verifies this key's tokens with, as JWKs (RFC 7517). Each carries
     * its RFC 7638 thumbprint as `kid`, which the tokens name in their header. A symmetric key
     * has no public half: it publishes nothing, and its tokens carry no `kid`.
     *
     * @return list<array<string, string>>
     */
    public function publicJwks(): array;

    /**
     * The `jti` of a JWT this key signed, expired or not; null for any other string.
     */
    public function tokenIdOf(string $jwt): ?string;
}
