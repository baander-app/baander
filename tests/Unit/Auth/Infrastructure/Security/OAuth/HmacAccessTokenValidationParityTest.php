<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigningKey;
use App\Auth\Infrastructure\Security\OAuth\HmacAccessTokenSigningKey;

/** Access token validation when a secret tags the tokens with HMAC-SHA-256. */
final class HmacAccessTokenValidationParityTest extends AccessTokenValidationParityTestCase
{
    private static string $secret;
    private static string $secretPath;

    public static function setUpBeforeClass(): void
    {
        self::$secret = bin2hex(random_bytes(32));
        $path = tempnam(sys_get_temp_dir(), 'baander-parity-');
        self::assertNotFalse($path);
        chmod($path, 0600);
        file_put_contents($path, self::$secret . "\n");
        self::$secretPath = $path;
    }

    public static function tearDownAfterClass(): void
    {
        unlink(self::$secretPath);
    }

    protected function signingKey(): AccessTokenSigningKey
    {
        return new HmacAccessTokenSigningKey(self::$secretPath);
    }

    protected function signed(array $claims): string
    {
        return self::hs256($claims, self::$secret);
    }

    protected function signedByAnotherKey(array $claims): string
    {
        $anotherSecret = bin2hex(random_bytes(32));

        return self::hs256($claims, $anotherSecret);
    }

    /** An RS256 signature of a sound RSA key, as an instance that signed with a key pair issued. */
    protected function signedUnderTheOtherAlgorithm(array $claims): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $body = self::encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . self::encode($claims);
        self::assertTrue(openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256));

        return $body . '.' . self::base64Url($signature);
    }

    /** @param array<string, mixed> $claims */
    private static function hs256(array $claims, string $secret): string
    {
        $body = self::encode(['alg' => 'HS256', 'typ' => 'JWT']) . '.' . self::encode($claims);

        return $body . '.' . self::base64Url(hash_hmac('sha256', $body, $secret, true));
    }
}
