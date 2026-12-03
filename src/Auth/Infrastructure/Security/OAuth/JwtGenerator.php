<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\DTO\AccessTokenClaims;
use App\Auth\Application\Port\AccessTokenSigningKeyInterface;
use App\Auth\Application\Port\JwtGeneratorInterface;
use App\Auth\Domain\Model\OAuth\AccessToken;
use DateTimeImmutable;

/**
 * Generates JWT access tokens (RFC 9068) from the claims of a domain access token.
 *
 * Baander is both the issuer and the audience of its tokens, so `iss` and `aud` are the
 * same identifier. The signing key gives the JWT its header and signature.
 */
final class JwtGenerator implements JwtGeneratorInterface
{
    /** @param string $resourceServerUri The issuer identifier, which is also the audience */
    public function __construct(
        private readonly AccessTokenSigningKeyInterface $signingKey,
        private readonly string $resourceServerUri,
    ) {
    }

    public function generate(AccessToken $accessToken, ?string $dpopJkt = null): string
    {
        $clientId = $accessToken->getClient()->getPublicId()->toString();

        return $this->signingKey->sign(new AccessTokenClaims(
            issuer: $this->resourceServerUri,
            tokenId: $accessToken->getTokenId()->toString(),
            // The subject is the public user identity, or the public client identity for a client-only token.
            subject: $accessToken->getUser()?->getPublicId()->toString() ?? $clientId,
            clientId: $clientId,
            scopes: $accessToken->getScopeIdentifiers(),
            expiresAt: $accessToken->getExpiresAt() ?? new DateTimeImmutable('+1 hour'),
            dpopJkt: $dpopJkt,
        ));
    }
}
