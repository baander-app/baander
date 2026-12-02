<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Tests\Functional\TestCase;

/** The RFC 8414 document the application serves, with the signing algorithms its verifiers accept. */
final class AuthorizationServerMetadataEndpointTest extends TestCase
{
    /** A proof is signed with an EC or Ed25519 key; a client assertion may also come from an RSA key. */
    public function testTheServedDocumentListsTheAcceptedSigningAlgorithms(): void
    {
        $this->client->request('GET', '/.well-known/oauth-authorization-server');

        $metadata = $this->assertJsonResponse($this->client->getResponse(), 200);
        self::assertSame(['EdDSA', 'ES256', 'ES384', 'ES512'], $metadata['dpop_signing_alg_values_supported']);
        self::assertSame(
            ['EdDSA', 'ES256', 'ES384', 'ES512', 'PS256', 'RS256', 'RS384', 'RS512'],
            $metadata['token_endpoint_auth_signing_alg_values_supported'],
        );
    }
}
