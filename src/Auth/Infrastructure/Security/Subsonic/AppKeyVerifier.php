<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\Subsonic;

use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\AppKeySecret;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;

/**
 * Finds the app key a request signs in with.
 *
 * A key counts in every mode only while its sealed copy opens under the current encryption key, so
 * an operator who replaces an exposed AUTH_TOTP_ENCRYPTION_KEY ends the keys sealed under it.
 */
final readonly class AppKeyVerifier
{
    /** Apps send the key with every request, and a list of keys needs no finer time than this. */
    private const string USE_RECORDED_EVERY = '1 hour';

    public function __construct(
        private AppKeyRepositoryInterface $keys,
        private SubsonicCredentialCipherInterface $cipher,
        private ClockInterface $clock,
    ) {
    }

    public function matching(AppKeySecret $presented): ?AppKey
    {
        $key = $presented->hash() |> $this->keys->findByHash(...);

        return $key !== null && $this->cipher->open($key->ciphertext) === $presented->toString() ? $key : null;
    }

    /** The key of this member whose md5(key + salt) the app sent. */
    public function matchingToken(Uuid $userId, string $salt, string $token): ?AppKey
    {
        return array_find(
            $this->keys->forUser($userId),
            fn (AppKey $key): bool => self::isToken($token, $this->cipher->open($key->ciphertext), $salt),
        );
    }

    public function recordUse(AppKey $key): void
    {
        $now = $this->clock->now();
        $staleBefore = $now->modify('-' . self::USE_RECORDED_EVERY);
        if ($key->lastUsedAt === null || $key->lastUsedAt < $staleBefore) {
            $this->keys->recordUse($key->id, $now, $staleBefore);
        }
    }

    public static function isToken(string $token, #[\SensitiveParameter] ?string $secret, string $salt): bool
    {
        return $secret !== null && hash_equals(md5($secret . $salt), strtolower($token));
    }
}
