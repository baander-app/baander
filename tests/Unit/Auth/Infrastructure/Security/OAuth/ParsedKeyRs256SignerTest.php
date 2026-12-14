<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Infrastructure\Security\OAuth\ParsedKeyRs256Signer;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key\InMemory;
use PHPUnit\Framework\TestCase;

/** The RS256 signer that keeps the parsed public key: what it verifies, what it refuses, and when it parses. */
final class ParsedKeyRs256SignerTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(static fn(string $file): bool => is_file($file) && unlink($file), $this->files);
    }

    public function testItVerifiesWhatItsKeySignedAndRefusesAnotherKeysSignature(): void
    {
        $signer = new ParsedKeyRs256Signer();
        [$private, $public] = self::pair();
        [$otherPrivate] = self::pair();
        $payload = 'header.claims';

        $signature = $signer->sign($payload, InMemory::plainText($private));

        self::assertSame('RS256', $signer->algorithmId());
        self::assertTrue($signer->verify($signature, $payload, InMemory::plainText($public)));
        self::assertFalse($signer->verify($signature, 'header.other', InMemory::plainText($public)));
        self::assertFalse($signer->verify($signer->sign($payload, InMemory::plainText($otherPrivate)), $payload, InMemory::plainText($public)));
    }

    public function testAKeyOfAnotherPairIsHonouredAfterTheFirstWasKept(): void
    {
        $signer = new ParsedKeyRs256Signer();
        [$private, $public] = self::pair();
        [$otherPrivate, $otherPublic] = self::pair();
        $signature = $signer->sign('payload', InMemory::plainText($private));

        self::assertTrue($signer->verify($signature, 'payload', InMemory::plainText($public)));
        self::assertFalse($signer->verify($signature, 'payload', InMemory::plainText($otherPublic)));
        self::assertTrue($signer->verify($signer->sign('payload', InMemory::plainText($otherPrivate)), 'payload', InMemory::plainText($otherPublic)));
    }

    public function testAPublicKeyUnder2048BitsIsRefused(): void
    {
        [, $public] = self::pair(1024);

        $this->expectException(InvalidKeyProvided::class);

        new ParsedKeyRs256Signer()->verify('signature', 'payload', InMemory::plainText($public));
    }

    public function testAPublicKeyThatIsNotRsaIsRefused(): void
    {
        $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($ec);
        $details = openssl_pkey_get_details($ec);
        self::assertNotFalse($details);

        $this->expectException(InvalidKeyProvided::class);

        new ParsedKeyRs256Signer()->verify('signature', 'payload', InMemory::plainText($details['key']));
    }

    /**
     * OpenSSL reads a `file://` key from disk on every parse, so a key file removed after the
     * first verification still verifies only when the second one reuses the parsed key.
     */
    public function testTwoVerificationsWithTheSameKeyParseItOnce(): void
    {
        $signer = new ParsedKeyRs256Signer();
        [$private, $public] = self::pair();
        $file = tempnam(sys_get_temp_dir(), 'baander-rs256-');
        self::assertNotFalse($file);
        $this->files[] = $file;
        file_put_contents($file, $public);
        $key = InMemory::plainText('file://' . $file);
        $signature = $signer->sign('payload', InMemory::plainText($private));

        self::assertTrue($signer->verify($signature, 'payload', $key));
        unlink($file);

        self::assertTrue($signer->verify($signature, 'payload', $key));
    }

    /** @return array{string, string} The private and the public PEM of a new RSA key */
    private static function pair(int $bits = 2048): array
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);

        return [$private, $details['key']];
    }
}
