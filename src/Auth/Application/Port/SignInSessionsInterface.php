<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Sign-in sessions as other contexts may hold on to them: a session is a refresh-token chain,
 * named by its chain ID, which survives every rotation and ends with a logout, a credential
 * change made from another session, a revocation of the issuing client, a detected refresh
 * token reuse, a disable or the chain's absolute expiry.
 */
interface SignInSessionsInterface
{
    /**
     * The refresh-token chain ID of the access token that authenticated the main request;
     * null when the request carries no access token or the token is unknown or in no chain.
     */
    public function currentChain(): ?string;

    /**
     * Whether the member is still signed in through the chain, as stored now: a refresh of the
     * chain could succeed. A malformed chain ID answers false.
     */
    public function isLive(string $chainId, Uuid $member): bool;
}
