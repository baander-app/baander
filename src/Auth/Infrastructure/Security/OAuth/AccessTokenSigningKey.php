<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\DTO\AccessTokenClaims;
use App\Auth\Application\Port\AccessTokenSigningKeyInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Key;
use Lcobucci\JWT\Token\Builder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use RuntimeException;
use SensitiveParameter;

/**
 * The JWT form of an access token, shared by the signing keys of both modes.
 *
 * A subclass holds one mode's key material and checks it when it is built. Signing and
 * verifying use that subclass's signer only: the `alg` header of a presented JWT is
 * compared with the signer's algorithm and never selects one.
 */
abstract class AccessTokenSigningKey implements AccessTokenSigningKeyInterface
{
    private const string TOKEN_TYPE = 'at+jwt';

    /**
     * @param string|null $keyId The `kid` header of the tokens this key signs; none when null
     * @throws RuntimeException when the key cannot sign, or cannot verify what it signed
     */
    protected function __construct(
        private readonly Signer $signer,
        #[SensitiveParameter]
        private readonly Key $signingKey,
        private readonly Key $verificationKey,
        private readonly ?string $keyId = null,
    ) {
        $this->signAndVerifyOnce();
    }

    /**
     * The key the setting selects. Only that mode's files are read, so an instance needs
     * no key material of the mode it does not run in.
     *
     * @param string $signing A value of {@see AccessTokenSigning}
     * @param bool $refusesCommittedSecret Whether the HMAC mode refuses a secret the repository commits
     * @throws InvalidArgumentException when the setting names no signing mode
     */
    public static function configured(string $signing, string $secretPath, string $privateKeyPath, string $publicKeyPath, bool $refusesCommittedSecret = true): self
    {
        return match (AccessTokenSigning::tryFrom($signing)) {
            AccessTokenSigning::Hmac => new HmacAccessTokenSigningKey($secretPath, $refusesCommittedSecret),
            AccessTokenSigning::Rsa => new RsaAccessTokenSigningKey($privateKeyPath, $publicKeyPath),
            null => throw new InvalidArgumentException(sprintf(
                'OAUTH_ACCESS_TOKEN_SIGNING must be "%s" or "%s", got "%s".',
                AccessTokenSigning::Hmac->value,
                AccessTokenSigning::Rsa->value,
                $signing,
            )),
        };
    }

    final public function sign(AccessTokenClaims $claims): string
    {
        $now = new DateTimeImmutable();
        $builder = Builder::new(new JoseEncoder(), ChainedFormatter::default())
            ->withHeader('typ', self::TOKEN_TYPE)
            ->issuedBy($claims->issuer)
            ->permittedFor($claims->issuer)
            ->identifiedBy($claims->tokenId)
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($claims->expiresAt)
            ->relatedTo($claims->subject)
            ->withClaim('scopes', array_values($claims->scopes))
            ->withClaim('client_id', $claims->clientId);
        if ($this->keyId !== null) {
            $builder = $builder->withHeader('kid', $this->keyId);
        }
        if ($claims->dpopJkt !== null) {
            $builder = $builder->withClaim('cnf', ['jkt' => $claims->dpopJkt]);
        }

        return $builder->getToken($this->signer, $this->signingKey)->toString();
    }

    final public function tokenIdOf(string $jwt): ?string
    {
        $tokenId = $this->verified($jwt)?->claims()->get('jti');

        return is_string($tokenId) && $tokenId !== '' ? $tokenId : null;
    }

    /**
     * The parsed JWT when this key signed it under this key's algorithm, whatever its
     * validity; null for any other string.
     */
    final public function verified(string $jwt): ?UnencryptedToken
    {
        if ($jwt === '') {
            return null;
        }

        try {
            $token = (new Parser(new JoseEncoder()))->parse($jwt);
        } catch (JwtException) {
            // Whatever does not parse as a JWT is not one of ours.
            return null;
        }

        return $token instanceof UnencryptedToken && (new Validator())->validate($token, new SignedWith($this->signer, $this->verificationKey))
            ? $token
            : null;
    }

    /**
     * The JWT library measures a key only when it signs or verifies (an RSA key below 2048
     * bits, an HMAC key below 256), and a private key from another pair passes until its
     * signatures fail to verify. One round trip at build time stops the web server's start on
     * either instead of failing every sign-in or every request.
     */
    private function signAndVerifyOnce(): void
    {
        $payload = random_bytes(32);
        try {
            $verified = $this->signer->verify($this->signer->sign($payload, $this->signingKey), $payload, $this->verificationKey);
        } catch (JwtException $unusable) {
            throw new RuntimeException('The access token signing key is unusable: ' . $unusable->getMessage());
        }
        if (!$verified) {
            throw new RuntimeException('The access token signing key does not verify its own signature: the private key and the public key are not one pair.');
        }
    }
}
