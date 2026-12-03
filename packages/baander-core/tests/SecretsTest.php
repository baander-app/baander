<?php

declare(strict_types=1);

namespace Baander\Core\Tests;

use Baander\Core\Secrets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretsTest extends TestCase
{
    /** 32 bytes whose base64 form uses both characters that differ between the two alphabets. */
    private const string BASE64_OF_32_BYTES = '+/+/+/+/+/+/+/+/+/+/+/+/+/+/+/+/+/+/+/+/+/8=';
    private const string BASE64URL_OF_32_BYTES = '-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_8';

    /** @return iterable<string, array{string}> */
    public static function secretsOf256Bits(): iterable
    {
        yield '64 hexadecimal characters' => [str_repeat('a1b2', 16)];
        yield '64 upper-case hexadecimal characters' => [str_repeat('A1B2', 16)];
        yield 'padded base64 of 32 bytes' => [self::BASE64_OF_32_BYTES];
        yield 'unpadded base64 of 32 bytes' => [rtrim(self::BASE64_OF_32_BYTES, '=')];
        yield '43-character base64url of 32 bytes' => [self::BASE64URL_OF_32_BYTES];
        yield 'padded base64url of 32 bytes' => [self::BASE64URL_OF_32_BYTES . '='];
    }

    #[DataProvider('secretsOf256Bits')]
    public function testASecretOf256BitsIsAccepted(string $value): void
    {
        self::assertNull(Secrets::secretProblem('APP_SECRET', $value));
    }

    /** @return iterable<string, array{string, string}> */
    public static function secretsBelow256Bits(): iterable
    {
        // Every hexadecimal string is also base64, and this one decodes to 33 bytes.
        yield '44 hexadecimal characters' => [str_repeat('a1b2', 11), 'a hexadecimal value needs 64 characters'];
        yield '63 hexadecimal characters' => [str_repeat('a', 63), 'a hexadecimal value needs 64 characters'];
        yield 'base64 of 31 bytes' => [str_repeat('+/+/', 10) . '+w==', 'a base64 or base64url value must decode to 32 bytes'];
        yield 'base64url of 31 bytes' => [str_repeat('-_-_', 10) . '-w', 'a base64 or base64url value must decode to 32 bytes'];
    }

    #[DataProvider('secretsBelow256Bits')]
    public function testASecretBelow256BitsIsRefused(string $value, string $reason): void
    {
        $problem = Secrets::secretProblem('APP_SECRET', $value);

        self::assertSame('APP_SECRET holds less than 256 bits: ' . $reason . '.', $problem);
    }

    /** @return iterable<string, array{string}> */
    public static function valuesInNoAcceptedEncoding(): iterable
    {
        yield '64 characters with a character of neither alphabet' => [str_repeat('k9!x', 16)];
        yield 'both base64 alphabets mixed' => [str_repeat('+/-_', 11)];
        yield 'padding the length does not call for' => [str_repeat('+/+/', 11) . '='];
        yield 'a length no base64 text has' => [str_repeat('+/+/', 11) . '+'];
        yield 'a leading space' => [' ' . str_repeat('a1b2', 16)];
        yield 'a trailing line feed' => [str_repeat('a1b2', 16) . "\n"];
        yield 'a space inside' => [str_repeat('a1b2', 8) . ' ' . str_repeat('a1b2', 8)];
    }

    #[DataProvider('valuesInNoAcceptedEncoding')]
    public function testASecretInNoAcceptedEncodingIsRefusedWithTheEncodingsNamed(string $value): void
    {
        $problem = Secrets::secretProblem('STREAM_URL_HMAC_SECRET', $value);

        self::assertSame('STREAM_URL_HMAC_SECRET is neither hexadecimal nor base64 or base64url.', $problem);
    }

    /** @return iterable<string, array{string}> */
    public static function passwordsOf31Characters(): iterable
    {
        yield '31 letters' => [str_repeat('d', 31)];
        yield '31 characters of two bytes each' => [str_repeat('é', 31)];
        yield '31 bytes that are not UTF-8' => [str_repeat("\xff", 31)];
    }

    #[DataProvider('passwordsOf31Characters')]
    public function testAPasswordOf31CharactersIsRefused(string $password): void
    {
        $problem = Secrets::passwordProblem('DB_PASSWORD', $password);

        self::assertSame('DB_PASSWORD is shorter than 32 characters.', $problem);
    }

    /** @return iterable<string, array{string}> */
    public static function passwordsOf32Characters(): iterable
    {
        yield '32 letters' => [str_repeat('d', 32)];
        yield 'characters a URL reserves' => [str_repeat('@:/%+ #?', 4)];
        yield '32 characters of two bytes each' => [str_repeat('é', 32)];
        yield '32 bytes that are not UTF-8' => [str_repeat("\xff", 32)];
    }

    #[DataProvider('passwordsOf32Characters')]
    public function testAPasswordOf32CharactersIsAccepted(string $password): void
    {
        $problem = Secrets::passwordProblem('REDIS_PASSWORD', $password);

        self::assertNull($problem);
    }

    /** @return iterable<string, array{int, ?string}> */
    public static function base64KeyLengths(): iterable
    {
        yield '31 bytes' => [31, 'AUTH_TOTP_ENCRYPTION_KEY is shorter than 32 bytes.'];
        yield '32 bytes' => [32, null];
        yield '33 bytes' => [33, 'AUTH_TOTP_ENCRYPTION_KEY is longer than 32 bytes.'];
    }

    /** The TOTP cipher takes a key of exactly 32 bytes and refuses any other length when it is built. */
    #[DataProvider('base64KeyLengths')]
    public function testABase64KeyMustDecodeToExactly32Bytes(int $length, ?string $problem): void
    {
        $key = str_repeat("\xa5", $length) |> base64_encode(...);

        self::assertSame($problem, Secrets::base64KeyProblem('AUTH_TOTP_ENCRYPTION_KEY', $key));
    }

    public function testTheTestSecretsCommittedBeforeTheFloorRoseStayCommitted(): void
    {
        // Git history keeps all four, and each still reads as base64url of 32 bytes or more.
        $retiredSecrets = [
            'test-only-app-secret-never-use-in-production',
            'test-only-stream-url-secret-never-use-in-production',
            'fixture-test-only-app-secret-not-for-production',
            'fixture-test-only-stream-secret-not-for-production',
        ];
        foreach ($retiredSecrets as $retired) {
            self::assertNull(Secrets::secretProblem('APP_SECRET', $retired));
            self::assertTrue(Secrets::committed($retired));
        }
    }
}
