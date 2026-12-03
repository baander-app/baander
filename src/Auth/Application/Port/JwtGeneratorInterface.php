<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Domain\Model\OAuth\AccessToken;

interface JwtGeneratorInterface
{
    /**
     * Generate a JWT access token string from a domain AccessToken.
     *
     * The JWT carries the RFC 9068 claims and is signed with the access token signing key.
     *
     * @param string|null $dpopJkt The RFC 7638 thumbprint of the DPoP key the token is bound to; unbound when null
     */
    public function generate(AccessToken $accessToken, ?string $dpopJkt = null): string;
}
