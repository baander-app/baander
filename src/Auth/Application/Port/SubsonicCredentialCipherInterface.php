<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

/** Seals what signs a client in to the Subsonic-compatible API, app keys and Subsonic passwords, under AUTH_TOTP_ENCRYPTION_KEY. */
interface SubsonicCredentialCipherInterface
{
    public function seal(#[\SensitiveParameter] string $secret): string;

    /** Null when the ciphertext does not open under the configured key. */
    public function open(string $ciphertext): ?string;
}
