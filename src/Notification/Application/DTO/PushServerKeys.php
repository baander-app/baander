<?php

declare(strict_types=1);

namespace App\Notification\Application\DTO;

/** The VAPID key pair with which the server identifies itself to push services, in base64url. */
final readonly class PushServerKeys
{
    public function __construct(
        public string $publicKey,
        #[\SensitiveParameter]
        public string $privateKey,
    ) {}
}
