<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Swoole;

use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigningKey;
use App\Auth\Infrastructure\Swoole\AccessTokenSigningKeyStartupCheck;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The web server starts only on an access token secret of 256 bits. */
final class AccessTokenSigningKeyStartupCheckTest extends TestCase
{
    private string $secretPath;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-start-');
        self::assertNotFalse($path);
        chmod($path, 0600);
        $this->secretPath = $path;
    }

    protected function tearDown(): void
    {
        unlink($this->secretPath);
    }

    public function testASecretFileOf32HexadecimalCharactersStopsTheStartAndIsNamed(): void
    {
        file_put_contents($this->secretPath, bin2hex(random_bytes(16)) . "\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('The access token secret file "%s" holds less than 256 bits', $this->secretPath));

        $this->check()->boot();
    }

    public function testASecretFileOf64HexadecimalCharactersStarts(): void
    {
        file_put_contents($this->secretPath, bin2hex(random_bytes(32)) . "\n");

        $this->check()->boot();

        $this->addToAssertionCount(1);
    }

    /** The check as the container wires it: over the key the default signing mode builds when asked for. */
    private function check(): AccessTokenSigningKeyStartupCheck
    {
        return new AccessTokenSigningKeyStartupCheck(fn (): AccessTokenSigningKey => AccessTokenSigningKey::configured('hmac', $this->secretPath, '', ''));
    }
}
