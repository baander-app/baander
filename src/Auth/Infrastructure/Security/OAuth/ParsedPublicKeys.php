<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use Closure;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use OpenSSLAsymmetricKey;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Parsed public keys by their PEM, so a worker parses a key once and not on every verification.
 *
 * Parsing a key and reading its details costs more than the verification itself. The whole PEM
 * is the lookup key, so no other key can answer for it. Beyond the capacity the key kept the
 * longest is dropped and parsed again at its next use.
 */
#[Exclude]
final class ParsedPublicKeys
{
    /** @var array<string, OpenSSLAsymmetricKey> by PEM, the one kept the longest first */
    private array $keys = [];

    /**
     * @param positive-int              $capacity
     * @param Closure(int, int): void   $guard throws InvalidKeyProvided for an OpenSSL key type and size in bits the signer does not verify with
     */
    public function __construct(private readonly int $capacity, private readonly Closure $guard)
    {
    }

    /** @throws InvalidKeyProvided when the PEM holds no public key the guard accepts */
    public function get(string $pem): OpenSSLAsymmetricKey
    {
        return $this->keys[$pem] ?? $this->keep($pem, $this->parse($pem));
    }

    private function keep(string $pem, OpenSSLAsymmetricKey $key): OpenSSLAsymmetricKey
    {
        if (count($this->keys) >= $this->capacity) {
            unset($this->keys[array_key_first($this->keys)]);
        }

        return $this->keys[$pem] = $key;
    }

    private function parse(string $pem): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($key === false || $details === false) {
            throw InvalidKeyProvided::cannotBeParsed((string) openssl_error_string());
        }
        ($this->guard)($details['type'], $details['bits']);

        return $key;
    }
}
