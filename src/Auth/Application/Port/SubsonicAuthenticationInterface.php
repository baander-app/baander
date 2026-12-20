<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\SubsonicAccount;

/**
 * Authenticates the Subsonic-compatible API. The protocol sends either a plain password (`p`),
 * which may be the account password or the app-specific Subsonic password, or a salt and token
 * (`s`, `t`) whose token is md5(Subsonic password + salt). Accounts without a Subsonic password
 * can only use plain account-password authentication.
 */
interface SubsonicAuthenticationInterface
{
    public function authenticatePassword(string $username, string $password): ?SubsonicAccount;

    public function authenticateToken(string $username, string $salt, string $token): ?SubsonicAccount;
}
