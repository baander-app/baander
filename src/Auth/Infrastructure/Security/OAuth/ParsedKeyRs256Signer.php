<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * RS256 that parses the public key once instead of on every verification.
 *
 * It keeps the parsed key of the last PEM it was given and parses again only when the PEM
 * differs, so the `Key` argument stays honoured. The type and 2048-bit checks run at each
 * parse. Signing is the library's and still parses the private key per token.
 */
#[Exclude]
final readonly class ParsedKeyRs256Signer implements Signer
{
    private const int MINIMUM_KEY_LENGTH = 2048;

    private Sha256 $library;
    private ParsedPublicKeys $keys;

    public function __construct()
    {
        $this->library = new Sha256();
        $this->keys = new ParsedPublicKeys(1, static function (int $type, int $bits): void {
            if ($type !== OPENSSL_KEYTYPE_RSA) {
                throw InvalidKeyProvided::incompatibleKeyType('RSA', 'another type');
            }
            if ($bits < self::MINIMUM_KEY_LENGTH) {
                throw InvalidKeyProvided::tooShort(self::MINIMUM_KEY_LENGTH, $bits);
            }
        });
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
        return openssl_verify($payload, $expected, $this->keys->get($key->contents()), OPENSSL_ALGO_SHA256) === 1;
    }
}
