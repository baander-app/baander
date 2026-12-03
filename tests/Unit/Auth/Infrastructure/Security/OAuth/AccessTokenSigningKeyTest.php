<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\DTO\AccessTokenClaims;
use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigningKey;
use App\Auth\Infrastructure\Security\OAuth\HmacAccessTokenSigningKey;
use App\Auth\Infrastructure\Security\OAuth\RsaAccessTokenSigningKey;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What each signing key puts in a token's header and publishes, what a secret file must hold,
 * and which key the signing setting selects.
 */
final class AccessTokenSigningKeyTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    public function testAnHmacTaggedTokenNamesHs256CarriesNoKeyIdAndPublishesNoKey(): void
    {
        $key = new HmacAccessTokenSigningKey($this->secretFile());

        $header = self::header($key->sign($this->claims()));

        ksort($header);
        self::assertSame(['alg' => 'HS256', 'typ' => 'at+jwt'], $header);
        self::assertSame([], $key->publicJwks());
    }

    public function testAnRsaSignedTokenNamesRs256AndTheKeyIdOfTheOneKeyItPublishes(): void
    {
        [$private, $public] = $this->rsaKeyPair();
        $key = new RsaAccessTokenSigningKey($private, $public);

        $header = self::header($key->sign($this->claims()));
        $published = $key->publicJwks();

        self::assertCount(1, $published);
        self::assertSame(['kty', 'use', 'alg', 'kid', 'n', 'e'], array_keys($published[0]));
        self::assertSame(['RSA', 'sig', 'RS256'], [$published[0]['kty'], $published[0]['use'], $published[0]['alg']]);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $published[0]['kid'], 'The kid is the RFC 7638 SHA-256 thumbprint.');
        ksort($header);
        self::assertSame(['alg' => 'RS256', 'kid' => $published[0]['kid'], 'typ' => 'at+jwt'], $header);
    }

    /** @return iterable<string, array{string}> */
    public static function secretsOf256Bits(): iterable
    {
        yield '64 hexadecimal characters' => [bin2hex(random_bytes(32))];
        yield '64 hexadecimal characters and a line ending' => [bin2hex(random_bytes(32)) . "\n"];
        yield 'base64 of 32 bytes' => [base64_encode(random_bytes(32))];
    }

    #[DataProvider('secretsOf256Bits')]
    public function testASecretFileOf256BitsBuildsAKeyThatRecognizesItsOwnTokens(string $contents): void
    {
        $key = new HmacAccessTokenSigningKey($this->file($contents));
        $claims = $this->claims();

        self::assertSame($claims->tokenId, $key->tokenIdOf($key->sign($claims)));
    }

    /** @return iterable<string, array{string}> */
    public static function secretsBelow256Bits(): iterable
    {
        yield '32 hexadecimal characters' => [bin2hex(random_bytes(16))];
        yield 'base64 of 24 bytes' => [base64_encode(random_bytes(24))];
    }

    #[DataProvider('secretsBelow256Bits')]
    public function testASecretFileBelow256BitsIsRefusedByNameAndNotByContent(string $contents): void
    {
        $path = $this->file($contents);

        try {
            new HmacAccessTokenSigningKey($path);
            self::fail('A secret below 256 bits must not build a key.');
        } catch (RuntimeException $refusal) {
            self::assertStringContainsString($path, $refusal->getMessage());
            self::assertStringContainsString('holds less than 256 bits', $refusal->getMessage());
            self::assertStringNotContainsString($contents, $refusal->getMessage());
        }
    }

    public function testAnEmptySecretFileIsRefusedByName(): void
    {
        $path = $this->file('');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);

        new HmacAccessTokenSigningKey($path);
    }

    public function testAMissingSecretFileIsRefusedByName(): void
    {
        $path = sys_get_temp_dir() . '/baander-no-such-secret-' . bin2hex(random_bytes(8));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);

        new HmacAccessTokenSigningKey($path);
    }

    /**
     * The JWT library refuses an RSA key below 2048 bits only when it signs, so without a
     * check at build time the web server would start and fail every sign-in.
     */
    public function testAnRsaPairBelow2048BitsIsRefusedWhenTheKeyIsBuilt(): void
    {
        [$private, $public] = $this->rsaKeyPair(1024);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('2048 bits');

        new RsaAccessTokenSigningKey($private, $public);
    }

    /** Without a check at build time, every token the server signs would fail its own verification. */
    public function testAPrivateKeyAndAPublicKeyOfTwoPairsAreRefusedWhenTheKeyIsBuilt(): void
    {
        [$private] = $this->rsaKeyPair();
        [, $public] = $this->rsaKeyPair();

        try {
            new RsaAccessTokenSigningKey($private, $public);
            self::fail('A private key and the public key of another pair must not build a signing key.');
        } catch (RuntimeException $refusal) {
            self::assertStringContainsString('pair', $refusal->getMessage());
            self::assertStringNotContainsString('PRIVATE KEY', $refusal->getMessage());
        }
    }

    /** An instance holds the key material of the mode it runs in and needs none of the other. */
    public function testTheSettingSelectsTheKeyAndOnlyItsFilesAreRead(): void
    {
        $absent = sys_get_temp_dir() . '/baander-absent-' . bin2hex(random_bytes(8));
        [$private, $public] = $this->rsaKeyPair();

        $hmac = AccessTokenSigningKey::configured('hmac', $this->secretFile(), $absent, $absent);
        $rsa = AccessTokenSigningKey::configured('rsa', $absent, $private, $public);

        self::assertSame('HS256', self::header($hmac->sign($this->claims()))['alg']);
        self::assertSame('RS256', self::header($rsa->sign($this->claims()))['alg']);
    }

    /** @return iterable<string, array{string}> */
    public static function settingsThatNameNoMode(): iterable
    {
        yield 'an empty value' => [''];
        yield 'an algorithm name' => ['HS256'];
        yield 'no signature' => ['none'];
        yield 'another case' => ['HMAC'];
    }

    #[DataProvider('settingsThatNameNoMode')]
    public function testASettingThatNamesNoModeIsRefused(string $signing): void
    {
        [$private, $public] = $this->rsaKeyPair();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('OAUTH_ACCESS_TOKEN_SIGNING');

        AccessTokenSigningKey::configured($signing, $this->secretFile(), $private, $public);
    }

    private function claims(): AccessTokenClaims
    {
        return new AccessTokenClaims(
            issuer: 'https://baander.app',
            tokenId: bin2hex(random_bytes(20)),
            subject: 'listener-public-id',
            clientId: 'client-public-id',
            scopes: ['library'],
            expiresAt: new DateTimeImmutable('+10 minutes'),
        );
    }

    /** @return array<string, mixed> The JOSE header of a JWT */
    private static function header(string $jwt): array
    {
        $header = json_decode((string) base64_decode(strtr(explode('.', $jwt)[0], '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($header);

        return $header;
    }

    /** @return array{string, string} Paths of a fresh private and public PEM file */
    private function rsaKeyPair(int $bits = 2048): array
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privatePem));
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);

        return [$this->file($privatePem), $this->file($details['key'])];
    }

    /** The path of a secret file that holds 256 bits. */
    private function secretFile(): string
    {
        $secret = bin2hex(random_bytes(32));

        return $this->file($secret . "\n");
    }

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-jwt-');
        self::assertNotFalse($path);
        chmod($path, 0600);
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }
}
