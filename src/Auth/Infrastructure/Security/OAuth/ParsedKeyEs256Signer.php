<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Ecdsa\ConversionFailed;
use Lcobucci\JWT\Signer\Ecdsa\MultibyteStringConverter;
use Lcobucci\JWT\Signer\Ecdsa\Sha256;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * ES256 that keeps the parsed public keys it verifies with.
 *
 * A client signs every request's DPoP proof with one key, and every worker sees the keys of
 * many clients. Whoever sends a proof chooses its key, so the number kept is bounded; a key
 * that was dropped costs one parse. Signing is the library's.
 */
#[Exclude]
final readonly class ParsedKeyEs256Signer implements Signer
{
    private const int KEPT_KEYS = 256;
    private const int KEY_LENGTH = 256;

    /** The octets of the two 32-byte integers a JWS signature concatenates (RFC 7518 section 3.4). */
    private const int SIGNATURE_LENGTH = 64;

    private Sha256 $library;
    private MultibyteStringConverter $converter;
    private ParsedPublicKeys $keys;

    public function __construct()
    {
        $this->library = new Sha256();
        $this->converter = new MultibyteStringConverter();
        $this->keys = new ParsedPublicKeys(self::KEPT_KEYS, static function (int $type, int $bits): void {
            if ($type !== OPENSSL_KEYTYPE_EC) {
                throw InvalidKeyProvided::incompatibleKeyType('EC', 'another type');
            }
            if ($bits !== self::KEY_LENGTH) {
                throw InvalidKeyProvided::incompatibleKeyLength(self::KEY_LENGTH, $bits);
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

    /** @throws InvalidKeyProvided when the key is not on a 256-bit curve */
    public function verify(string $expected, string $payload, Key $key): bool
    {
        try {
            $signature = $this->converter->toAsn1($expected, self::SIGNATURE_LENGTH);
        } catch (ConversionFailed) {
            return false;
        }

        return openssl_verify($payload, $signature, $this->keys->get($key->contents()), OPENSSL_ALGO_SHA256) === 1;
    }
}
