<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use OpenSSLAsymmetricKey;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * RS256 that parses the public key once instead of on every verification.
 *
 * The library's signer calls `openssl_pkey_get_public` per call; this one keeps the parsed key
 * of the last PEM it was given and parses again only when the PEM differs, so the `Key`
 * argument stays honoured. The type and 2048-bit checks run at each parse. Signing is the
 * library's and still parses the private key per token.
 */
#[Exclude]
final class ParsedKeyRs256Signer implements Signer
{
    private const int MINIMUM_KEY_LENGTH = 2048;

    private readonly Sha256 $library;
    private ?string $parsedFrom = null;
    private ?OpenSSLAsymmetricKey $parsed = null;

    public function __construct()
    {
        $this->library = new Sha256();
    }

    public function algorithmId(): string
    {
        return $this->library->algorithmId();
    }

    public function sign(string $payload, Key $key): string
    {
        return $this->library->sign($payload, $key);
    }

    /** @throws InvalidKeyProvided when the key is no RSA key or has under 2048 bits */
    public function verify(string $expected, string $payload, Key $key): bool
    {
        return openssl_verify($payload, $expected, $this->publicKey($key->contents()), OPENSSL_ALGO_SHA256) === 1;
    }

    private function publicKey(string $pem): OpenSSLAsymmetricKey
    {
        if ($this->parsed !== null && $this->parsedFrom === $pem) {
            return $this->parsed;
        }

        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw InvalidKeyProvided::cannotBeParsed((string) openssl_error_string());
        }

        $details = openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA) {
            throw InvalidKeyProvided::incompatibleKeyType('RSA', 'another type');
        }
        if ($details['bits'] < self::MINIMUM_KEY_LENGTH) {
            throw InvalidKeyProvided::tooShort(self::MINIMUM_KEY_LENGTH, $details['bits']);
        }

        $this->parsedFrom = $pem;

        return $this->parsed = $key;
    }
}
