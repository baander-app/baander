<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigningKey;
use App\Auth\Infrastructure\Security\OAuth\RsaAccessTokenSigningKey;
use OpenSSLAsymmetricKey;

/** Access token validation when an RSA key pair signs the tokens. */
final class RsaAccessTokenValidationParityTest extends AccessTokenValidationParityTestCase
{
    private static OpenSSLAsymmetricKey $key;
    private static string $publicPem;
    private static string $privateKeyPath;
    private static string $publicKeyPath;

    public static function setUpBeforeClass(): void
    {
        self::$key = self::rsaKey();
        self::assertTrue(openssl_pkey_export(self::$key, $privatePem));
        $details = openssl_pkey_get_details(self::$key);
        self::assertIsArray($details);
        self::$publicPem = $details['key'];
        self::$privateKeyPath = self::keyFile($privatePem);
        self::$publicKeyPath = self::keyFile(self::$publicPem);
    }

    public static function tearDownAfterClass(): void
    {
        unlink(self::$privateKeyPath);
        unlink(self::$publicKeyPath);
    }

    protected function signingKey(): AccessTokenSigningKey
    {
        return new RsaAccessTokenSigningKey(self::$privateKeyPath, self::$publicKeyPath);
    }

    protected function signed(array $claims): string
    {
        return self::rs256($claims, self::$key);
    }

    protected function signedByAnotherKey(array $claims): string
    {
        return self::rs256($claims, self::rsaKey());
    }

    /** An HMAC tag keyed with the text of the public key, which anyone may read. */
    protected function signedUnderTheOtherAlgorithm(array $claims): string
    {
        $body = self::encode(['alg' => 'HS256', 'typ' => 'JWT']) . '.' . self::encode($claims);

        return $body . '.' . self::base64Url(hash_hmac('sha256', $body, self::$publicPem, true));
    }

    /** @param array<string, mixed> $claims */
    private static function rs256(array $claims, OpenSSLAsymmetricKey $key): string
    {
        $body = self::encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . self::encode($claims);
        self::assertTrue(openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256));

        return $body . '.' . self::base64Url($signature);
    }

    private static function rsaKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);

        return $key;
    }

    private static function keyFile(string $pem): string
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-parity-');
        self::assertNotFalse($path);
        chmod($path, 0600);
        file_put_contents($path, $pem);

        return $path;
    }
}
