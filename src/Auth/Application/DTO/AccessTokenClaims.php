<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What an access token states (RFC 9068): its identifier, whom it acts for, the client
 * that holds it, what it may reach and until when. Baander is the issuer and the audience
 * of its own tokens, so the issuer identifier is both claims.
 */
#[Exclude]
final readonly class AccessTokenClaims
{
    /**
     * @param string        $issuer  The issuer identifier, which is also the audience
     * @param string        $subject The public ID of the user, or of the client for a token without a user
     * @param array<string> $scopes
     * @param string|null   $dpopJkt The RFC 7638 thumbprint of the DPoP key the token is bound to; unbound when null
     */
    public function __construct(
        public string $issuer,
        public string $tokenId,
        public string $subject,
        public string $clientId,
        public array $scopes,
        public DateTimeImmutable $expiresAt,
        public ?string $dpopJkt = null,
    ) {
    }
}
