<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Infrastructure\Security\OAuth\ParsedKeyEs256Signer;
use Lcobucci\JWT\Signer\Ecdsa\Sha256;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key\InMemory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The ES256 signer that keeps parsed public keys: what it verifies, what it refuses, and when it parses. */
final class ParsedKeyEs256SignerTest extends TestCase
{
    private const int KEPT_KEYS = 256;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(static fn(string $file): bool => is_file($file) && unlink($file), $this->files);
    }

    /** Keys and signatures of random size cover the integers that need and lose a leading zero byte. */
    public function testItAnswersAsTheLibraryDoes(): void
    {
        $signer = new ParsedKeyEs256Signer();
        $library = new Sha256();
        [$otherPrivate] = self::pair();
        self::assertSame('ES256', $signer->algorithmId());

        for ($round = 0; $round < 40; ++$round) {
            [$private, $public] = self::pair();
            $signature = $library->sign('header.claims', InMemory::plainText($private));
            $forged = $library->sign('header.claims', InMemory::plainText($otherPrivate));

            self::assertTrue($signer->verify($signature, 'header.claims', InMemory::plainText($public)));
            self::assertFalse($signer->verify($signature, 'header.other', InMemory::plainText($public)));
            self::assertFalse($signer->verify($forged, 'header.claims', InMemory::plainText($public)));
            self::assertTrue($library->verify($signer->sign('payload', InMemory::plainText($private)), 'payload', InMemory::plainText($public)));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function malformedSignatures(): iterable
    {
        yield 'empty' => [''];
        yield 'one byte short' => [str_repeat("\x01", 63)];
        yield 'one byte long' => [str_repeat("\x01", 65)];
        yield 'both integers zero' => [str_repeat("\x00", 64)];
    }

    #[DataProvider('malformedSignatures')]
    public function testAMalformedSignatureDoesNotVerify(string $signature): void
    {
        self::assertFalse(new ParsedKeyEs256Signer()->verify($signature, 'payload', InMemory::plainText(self::pair()[1])));
    }

    /** @return iterable<string, array{string}> */
    public static function otherKeys(): iterable
    {
        yield 'an EC key on another curve' => [self::pair('secp384r1')[1]];
        yield 'an RSA key' => [self::publicPem(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA])];
        yield 'no key' => ['not a key'];
    }

    #[DataProvider('otherKeys')]
    public function testAKeyEs256DoesNotUseIsRefusedEveryTime(string $public): void
    {
        $signer = new ParsedKeyEs256Signer();
        foreach (['first', 'second'] as $use) {
            try {
                $signer->verify(str_repeat("\x01", 64), 'payload', InMemory::plainText($public));
                self::fail('The ' . $use . ' use must be refused.');
            } catch (InvalidKeyProvided $refusal) {
                self::assertNotSame('', $refusal->getMessage());
            }
        }
    }

    /**
     * OpenSSL reads a `file://` key from disk on every parse, so a key whose file is gone
     * verifies only as long as its parsed form is kept.
     */
    public function testAKeyStaysParsedUntilTheNumberKeptIsReached(): void
    {
        $signer = new ParsedKeyEs256Signer();
        [$private, $public] = self::pair();
        $file = tempnam(sys_get_temp_dir(), 'baander-es256-');
        self::assertNotFalse($file);
        $this->files[] = $file;
        file_put_contents($file, $public);
        $key = InMemory::plainText('file://' . $file);
        $signature = $signer->sign('payload', InMemory::plainText($private));
        self::assertTrue($signer->verify($signature, 'payload', $key));
        unlink($file);

        for ($others = 1; $others < self::KEPT_KEYS; ++$others) {
            $signer->verify($signature, 'payload', InMemory::plainText(self::pair()[1]));
        }
        self::assertTrue($signer->verify($signature, 'payload', $key));

        $signer->verify($signature, 'payload', InMemory::plainText(self::pair()[1]));
        $this->expectException(InvalidKeyProvided::class);
        $signer->verify($signature, 'payload', $key);
    }

    /** @return array{string, string} The private and the public PEM of a new EC key */
    private static function pair(string $curve = 'prime256v1'): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);

        return [$private, $details['key']];
    }

    /** @param array<string, int> $options */
    private static function publicPem(array $options): string
    {
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);

        return $details['key'];
    }
}
