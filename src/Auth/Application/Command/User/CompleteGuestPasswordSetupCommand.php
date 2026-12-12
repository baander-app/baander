<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

/**
 * Sets a guest's first password and starts their first session, authorized by the setup token.
 * The address becomes the guest's sign-in name once its verification link is used.
 */
final readonly class CompleteGuestPasswordSetupCommand
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        public string $email,
        #[\SensitiveParameter]
        public string $password,
        /** The JWK thumbprint of the DPoP key the session is bound to. */
        public string $dpopJkt,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
        public ?string $clientFingerprint = null,
    ) {
    }
}
