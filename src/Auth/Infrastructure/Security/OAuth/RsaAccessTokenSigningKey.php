<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use League\OAuth2\Server\CryptKey;
use LogicException;
use OpenSSLAsymmetricKey;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The RSA key pair that signs access tokens with RS256, read from its two PEM files when built.
 *
 * The tokens name the key's RFC 7638 thumbprint as `kid`, and the key set publishes the
 * public half under the same `kid`, so a third party can verify a token.
 */
#[Exclude]
final class RsaAccessTokenSigningKey extends AccessTokenSigningKey
{
    /** @var array{kty: string, use: string, alg: string, kid: string, n: string, e: string} */
    private readonly array $jwk;

    /**
     * @throws LogicException   when a file is missing, unreadable or holds no key
     * @throws RuntimeException when a file holds a key that is not an RSA key, the key is
     *                          below 2048 bits, or the two files are not one pair
     */
    public function __construct(string $privateKeyPath, string $publicKeyPath)
    {
        $private = new CryptKey($privateKeyPath);
        $public = new CryptKey($publicKeyPath);
        $passPhrase = $private->getPassPhrase() ?? '';
        $privateKey = openssl_pkey_get_private($private->getKeyContents(), $passPhrase)
            ?: throw new RuntimeException('Failed to parse the access token signing key.');
        $publicKey = openssl_pkey_get_public($public->getKeyContents())
            ?: throw new RuntimeException('Failed to parse the access token public key.');
        $this->jwk = self::jwkOf($publicKey);

        parent::__construct(
            new Sha256(),
            InMemory::plainText($private->getKeyContents(), $passPhrase),
            InMemory::plainText($public->getKeyContents()),
            self::jwkOf($privateKey)['kid'],
        );
    }

    public function publicJwks(): array
    {
        return [$this->jwk];
    }

    /**
     * The public JWK of an RSA key, private or public, with its RFC 7638 thumbprint as `kid`.
     *
     * @return array{kty: string, use: string, alg: string, kid: string, n: string, e: string}
     */
    private static function jwkOf(OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);
        if ($details === false || !isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new RuntimeException('The access token signing key is not an RSA key.');
        }

        $encoder = new JoseEncoder();
        $members = [
            'kty' => 'RSA',
            'n' => $encoder->base64UrlEncode($details['rsa']['n']),
            'e' => $encoder->base64UrlEncode($details['rsa']['e']),
        ];

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => DpopJwkThumbprint::compute($members),
            'n' => $members['n'],
            'e' => $members['e'],
        ];
    }
}
