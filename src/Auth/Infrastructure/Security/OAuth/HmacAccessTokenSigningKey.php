<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use Baander\Core\Secrets;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The secret that tags access tokens with HMAC-SHA-256 (HS256), read from its file when built.
 *
 * The file holds one line: the secret as hexadecimal or base64 text of at least 256 bits,
 * which {@see Secrets::secretProblem()} measures. That text is the HMAC key as it stands; it
 * is not decoded. A key that refuses committed secrets also refuses every value
 * {@see Secrets::committed()} lists: the test environment's secret is public in the repository
 * and its file ships in the release image. The key is symmetric, so the tokens carry no `kid`
 * (a key identifier derived from it would be a digest of the secret) and no key is published.
 */
#[Exclude]
final class HmacAccessTokenSigningKey extends AccessTokenSigningKey
{
    /**
     * @throws RuntimeException when the file is missing, unreadable, holds less than 256 bits or, when
     *                          committed secrets are refused, a committed secret; the message names the file
     */
    public function __construct(string $secretPath, bool $refusesCommittedSecret = true)
    {
        $secret = InMemory::plainText(self::secretIn($secretPath, $refusesCommittedSecret));

        parent::__construct(new Sha256(), $secret, $secret);
    }

    public function publicJwks(): array
    {
        return [];
    }

    /** @return non-empty-string */
    private static function secretIn(string $path, bool $refusesCommittedSecret): string
    {
        $file = sprintf('The access token secret file "%s"', $path);
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw new RuntimeException($file . ' does not exist or cannot be read.');
        }

        // The floor rule measures the value as given, so the one line ending a text file ends with goes first.
        $secret = (string) preg_replace('/\r?\n\z/', '', $contents);
        if ($secret === '') {
            throw new RuntimeException($file . ' is empty.');
        }
        $problem = $refusesCommittedSecret && Secrets::committed($secret)
            ? $file . ' holds a secret the repository commits.'
            : Secrets::secretProblem($file, $secret);
        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        return $secret;
    }
}
