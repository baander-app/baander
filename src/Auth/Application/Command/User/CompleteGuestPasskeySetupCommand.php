<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

/** Stores a guest's first passkey and starts their first session, authorized by the setup token. */
final readonly class CompleteGuestPasskeySetupCommand
{
    /** @param array<string, mixed> $response the JSON from navigator.credentials.create() */
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        public string $challengeKey,
        public array $response,
        public string $name,
        /** The JWK thumbprint of the DPoP key the session is bound to. */
        public string $dpopJkt,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
        public ?string $clientFingerprint = null,
    ) {
    }
}
