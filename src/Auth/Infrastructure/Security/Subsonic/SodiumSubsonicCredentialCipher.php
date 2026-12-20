<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\Subsonic;

use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use InvalidArgumentException;

/**
 * libsodium secretbox (XSalsa20-Poly1305) under AUTH_TOTP_ENCRYPTION_KEY, the same
 * installation-scoped encryption key TOTP secrets use. The stored value is the random 24-byte
 * nonce followed by the box, base64-encoded for a text column. A Subsonic password is an app-specific credential; a leak of the
 * database alone cannot open it without the deployment's key.
 */
final readonly class SodiumSubsonicCredentialCipher implements SubsonicCredentialCipherInterface
{
    private const int KEY_BYTES = 32;
    private const int NONCE_BYTES = 24;

    private string $key;

    /** @param string $encodedKey The 32-byte key, base64-encoded */
    public function __construct(#[\SensitiveParameter] string $encodedKey)
    {
        $key = base64_decode($encodedKey, true);
        if ($key === false || strlen($key) !== self::KEY_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'AUTH_TOTP_ENCRYPTION_KEY must be %d bytes, base64-encoded.',
                self::KEY_BYTES,
            ));
        }
        $this->key = $key;
    }

    public function seal(string $password): string
    {
        $nonce = random_bytes(self::NONCE_BYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($password, $nonce, $this->key));
    }

    public function open(string $ciphertext): ?string
    {
        $sealed = base64_decode($ciphertext, true);
        if ($sealed === false || strlen($sealed) <= self::NONCE_BYTES) {
            return null;
        }
        $password = sodium_crypto_secretbox_open(
            substr($sealed, self::NONCE_BYTES),
            substr($sealed, 0, self::NONCE_BYTES),
            $this->key,
        );

        return $password === false ? null : $password;
    }
}
