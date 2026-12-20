<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

/** Seals the app-specific Subsonic password for storage under the installation's secret key. */
interface SubsonicCredentialCipherInterface
{
    public function seal(string $password): string;

    /** Null when the ciphertext does not open under the configured key. */
    public function open(string $ciphertext): ?string;
}
