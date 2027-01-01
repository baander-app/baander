<?php

declare(strict_types=1);

namespace App\Notification\Application\DTO;

final readonly class PushSubscriptionRegistration
{
    public function __construct(
        public string $endpoint,
        public string $publicKey,
        public string $authKey,
        public string $contentEncoding,
        public ?string $userAgent = null,
        /** The sign-in that the subscription ends with. Null for a client that signs in without one. */
        public ?string $chainId = null,
        /** The server's public key that the browser subscribed with. */
        public ?string $serverKey = null,
    ) {
    }
}
