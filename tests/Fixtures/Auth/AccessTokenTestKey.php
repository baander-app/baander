<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Auth;

use App\Auth\Infrastructure\Doctrine\Entity\OAuth\AccessTokenEntity;
use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigning;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The key a server signs its access tokens with, held by a test or drill that makes tokens
 * outside the application's signing code: the secret's text in the HMAC mode, the RSA
 * private key in the RSA mode.
 */
final readonly class AccessTokenTestKey
{
    private function __construct(
        public AccessTokenSigning $signing,
        #[\SensitiveParameter] private string $key,
        private ?string $publicKey = null,
    ) {
    }

    /**
     * Writes a new key where a {@see ProductionOAuthKernel} over the directory reads it, as
     * {@see writeTo()} does. Without a mode it takes the one OAUTH_ACCESS_TOKEN_SIGNING selects,
     * as the kernel does.
     */
    public static function create(string $directory, ?AccessTokenSigning $signing = null): self
    {
        $key = self::generate($signing);
        $key->writeTo($directory);

        return $key;
    }

    /** A new key of the mode, or of the one OAUTH_ACCESS_TOKEN_SIGNING selects. */
    public static function generate(?AccessTokenSigning $signing = null): self
    {
        $signing ??= AccessTokenSigning::from(getenv('OAUTH_ACCESS_TOKEN_SIGNING') ?: AccessTokenSigning::Hmac->value);
        if ($signing === AccessTokenSigning::Hmac) {
            return new self($signing, bin2hex(random_bytes(32)));
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($key === false || $details === false || !openssl_pkey_export($key, $privateKey)) {
            throw new \RuntimeException('Could not generate the RSA key pair.');
        }

        return new self($signing, $privateKey, $details['key']);
    }

    /**
     * Writes the key where a {@see ProductionOAuthKernel} over the directory reads it:
     * `access-token.secret` in the HMAC mode, `private.pem` and `public.pem` in the RSA mode.
     */
    public function writeTo(string $directory): void
    {
        if ($this->signing === AccessTokenSigning::Hmac) {
            self::write($directory . '/access-token.secret', $this->key . "\n");

            return;
        }
        self::write($directory . '/private.pem', $this->key);
        self::write($directory . '/public.pem', $this->publicKey ?? throw new \LogicException('A key read from a container has no public half to write.'));
    }

    /** The key of the mode a booted container is configured with, read from the file it names. */
    public static function of(ContainerInterface $container): self
    {
        $signing = AccessTokenSigning::from((string) $container->getParameter('auth.access_token.signing'));
        $path = (string) $container->getParameter($signing === AccessTokenSigning::Hmac ? 'auth.access_token.secret_path' : 'auth.private_key_path');
        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw new \RuntimeException(sprintf('The %s key file %s cannot be read.', $signing->value, $path));
        }

        // The server takes the secret file's one line without its line ending.
        return new self($signing, $signing === AccessTokenSigning::Hmac ? (string) preg_replace('/\r?\n\z/', '', $contents) : $contents);
    }

    /**
     * The row's access token, tagged or signed as the server does in this key's mode.
     *
     * @param array<string, mixed> $claims merged over the row's claims, as {@see OAuthAccessTokenJwt::tag()} describes
     */
    public function token(AccessTokenEntity $token, string $audience = 'https://baander.app', array $claims = []): string
    {
        return match ($this->signing) {
            AccessTokenSigning::Hmac => OAuthAccessTokenJwt::tag($this->key, $token, $audience, $claims),
            AccessTokenSigning::Rsa => OAuthAccessTokenJwt::sign($this->key, $token, $audience, $claims),
        };
    }

    private static function write(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) !== strlen($contents) || !chmod($path, 0600)) {
            throw new \RuntimeException('Could not write ' . $path);
        }
    }
}
