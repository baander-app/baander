<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\SubsonicAccount;

/**
 * Authenticates the Subsonic-compatible API.
 *
 * An app key, which a member makes for one app, works in each of the protocol's modes: as API key, as
 * plain password (`p`) and behind a salt and token (`s`, `t`), where the token is md5(secret + salt).
 * The account's one Subsonic password, set by an operator, works in the last two, and the account
 * password as plain password only.
 */
interface SubsonicAuthenticationInterface
{
    public function authenticateKey(string $presented): ?SubsonicAccount;

    /** @param string|null $clientAddress whose refused account passwords are limited together */
    public function authenticatePassword(string $username, string $password, ?string $clientAddress): ?SubsonicAccount;

    public function authenticateToken(string $username, string $salt, string $token): ?SubsonicAccount;
}
