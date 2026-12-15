<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\Passkey;

use App\Auth\Application\DTO\StepUpProof;

/**
 * A signed-in user removes one of their own passkeys, confirmed by a step-up proof. The
 * handler returns the credential IDs of the passkeys the user keeps.
 */
final readonly class DeletePasskeyCommand
{
    public function __construct(
        public string $userId,
        public string $passkeyPublicId,
        public StepUpProof $stepUp,
        /** The access token the request was made with; its session stays signed in. */
        public ?string $currentAccessTokenId = null,
    ) {
    }
}
