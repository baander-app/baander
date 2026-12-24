<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model\OAuth;

/** What storage says about an access token that is neither revoked nor expired, read together. */
final readonly class TokenStanding
{
    /**
     * @param SignInGrant $grant               the sign-in that began the token's chain
     * @param int         $credentialEpoch     the credential epoch the token was issued under
     * @param bool        $credentialsChanged  whether the user's credential epoch has moved past the token's
     * @param ?string     $clientFingerprint   the fingerprint every request with the token must send; null for an unbound token
     * @param ?string     $firstPartyClientId  the public ID of the token's client when that client is first-party
     */
    public function __construct(
        public SignInGrant $grant,
        public int $credentialEpoch,
        public bool $credentialsChanged = false,
        public ?string $clientFingerprint = null,
        public ?string $firstPartyClientId = null,
    ) {
    }
}
