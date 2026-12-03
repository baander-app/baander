<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Auth;

use App\Auth\Infrastructure\Doctrine\Entity\OAuth\AccessTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\TokenMetadataEntity;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Signs disposable access-token rows for production firewall acceptance tests, outside the
 * application's own signing code: {@see tag()} for a server in the default HMAC mode,
 * {@see sign()} for one that signs with an RSA key pair.
 */
final class OAuthAccessTokenJwt
{
    /**
     * Tags the claims the row implies with HMAC-SHA-256 under the server's access token secret:
     * the text of its secret file without the line ending.
     *
     * `$claims` are merged over the row's claims as {@see claims()} describes.
     *
     * @param array<string, mixed> $claims
     */
    public static function tag(#[\SensitiveParameter] string $secret, AccessTokenEntity $token, string $audience = 'https://baander.app', array $claims = []): string
    {
        $body = self::body('HS256', self::claims($token, $audience, $claims));

        return $body . '.' . SignedDpopProof::encode(hash_hmac('sha256', $body, $secret, true));
    }

    /**
     * Signs the claims the row implies with RS256 under the server's RSA private key.
     *
     * `$claims` are merged over the row's claims as {@see claims()} describes.
     *
     * @param array<string, mixed> $claims
     */
    public static function sign(string $privateKey, AccessTokenEntity $token, string $audience = 'https://baander.app', array $claims = []): string
    {
        $body = self::body('RS256', self::claims($token, $audience, $claims));
        if (!openssl_sign($body, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign disposable access token.');
        }

        return $body . '.' . SignedDpopProof::encode($signature);
    }

    /**
     * Persists the metadata row that binds the token to a client fingerprint.
     *
     * The authenticator compares the stored fingerprint with the `X-Baander-Client-Fingerprint`
     * request header and rejects the token on a mismatch.
     */
    public static function bindFingerprint(EntityManagerInterface $manager, AccessTokenEntity $token, string $fingerprint): TokenMetadataEntity
    {
        $metadata = new TokenMetadataEntity($token, clientFingerprint: $fingerprint);
        $manager->persist($metadata);
        $manager->flush();

        return $metadata;
    }

    /**
     * The claims the row implies, with `$claims` merged over them.
     *
     * An override replaces the derived claim verbatim, so `aud` can become a list or an object and a
     * claim can carry any JSON shape; a null override removes the claim. `exp` is the row's expiry,
     * so an expired token is a row whose expiry lies in the past and the JWT and the row agree. Baander
     * is its own issuer and audience, so `iss` is the audience too.
     *
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    private static function claims(AccessTokenEntity $token, string $audience, array $claims): array
    {
        $subject = $token->getUserIdentifier();
        $thumbprint = $token->getDpopJkt();
        if ($subject === null || $thumbprint === null) {
            throw new \InvalidArgumentException('Acceptance tokens must have a user and a DPoP key.');
        }

        return array_filter([
            'iss' => $audience,
            'jti' => $token->getTokenId(),
            'sub' => $subject,
            'aud' => $audience,
            'client_id' => $token->getClient()->getIdentifier(),
            'scopes' => $token->getScopeIdentifiers() ?? [],
            'iat' => time(),
            'nbf' => time() - 1,
            'exp' => $token->getExpiryDateTime()->getTimestamp(),
            'cnf' => ['jkt' => $thumbprint],
            ...$claims,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The header and payload segments, which the signature covers.
     *
     * @param array<string, mixed> $claims
     */
    private static function body(string $algorithm, array $claims): string
    {
        return SignedDpopProof::encode(json_encode(['alg' => $algorithm, 'typ' => 'JWT'], JSON_THROW_ON_ERROR)) . '.'
            . SignedDpopProof::encode(json_encode($claims, JSON_THROW_ON_ERROR));
    }
}
