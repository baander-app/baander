<?php

declare(strict_types=1);

namespace App\Auth\Application;

use App\Auth\Domain\Model\OAuth\SignInGrant;

/**
 * The built-in client that a television signs in through with the device authorization grant,
 * and what its tokens reach beyond those of any other delegated client.
 *
 * An administrator sees every library without a grant, and so they do on a television: a token
 * that they approved there reads all libraries. It carries no other administrator authority. The
 * client is public, so whoever gets an administrator to approve a code reads as much; the page of
 * the approval says so.
 */
final class TvDeviceClient
{
    /**
     * The box's build carries it as its client_id; the client is public, so the ID alone
     * identifies it, and every installation has the same one.
     */
    public const string PUBLIC_ID = 'baander_tv_device_001';

    /** The scopes the client requests, as the box's build sends them in `scope`. */
    public const string SCOPES = 'profile library playlist preferences live';

    /** @param list<string> $scopes */
    public static function readsAllLibraries(string $clientId, SignInGrant $grant, array $scopes, bool $administrator): bool
    {
        return $administrator
            && $clientId === self::PUBLIC_ID
            && $grant === SignInGrant::DeviceCode
            && in_array('library', $scopes, true);
    }
}
