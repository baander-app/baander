<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

/**
 * How access tokens are signed, as the `auth.access_token.signing` setting names it.
 */
enum AccessTokenSigning: string
{
    /** An HMAC-SHA-256 tag under the secret file; the mode of an instance that selects none. */
    case Hmac = 'hmac';

    /** A signature of the RSA key pair, whose public half the key set publishes. */
    case Rsa = 'rsa';
}
