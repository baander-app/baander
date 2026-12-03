<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigning;

/** Every case of the production firewall acceptance test with access tokens signed by an RSA key pair. */
final class OAuthFirewallAcceptanceInRsaModeTest extends OAuthFirewallAcceptanceTest
{
    protected function signing(): AccessTokenSigning
    {
        return AccessTokenSigning::Rsa;
    }
}
