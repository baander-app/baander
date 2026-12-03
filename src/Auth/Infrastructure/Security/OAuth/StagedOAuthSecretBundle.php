<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\Exception\OAuthSecretBundleVersionUnsupported;
use App\Auth\Application\Port\OAuthSecretBundleInterface;
use Closure;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * Separates filesystem preparation from database invalidation and operator cutover.
 *
 * A bundle stages the access token signing key of one mode: an HMAC secret, or an RSA key
 * pair, with the `oauth.env` lines that select the mode and name its files. A manifest names
 * the mode and the SHA-256 of every other file. Only the current manifest version is read: a
 * bundle is staged shortly before its cutover, so an older one is staged again, not converted.
 */
final readonly class StagedOAuthSecretBundle implements OAuthSecretBundleInterface
{
    private const string MANIFEST = 'manifest.json';
    private const string ENVIRONMENT = 'oauth.env';
    private const string SECRET = 'access-token.secret';
    private const string PRIVATE_KEY = 'private.key';
    private const string PUBLIC_KEY = 'public.key';
    private const array RSA_KEY_SIZES = [2048, 4096];
    private const int MAX_BYTES = 8192;
    private const string UNPREPARED = 'OAuth secret bundle could not be prepared.';

    public function prepareHmac(string $directory): void
    {
        // 256 random bits as 64 hexadecimal digits: the access token secret floor, met by its first rule.
        $this->prepare($directory, AccessTokenSigning::Hmac, static fn (): array => [self::SECRET => bin2hex(random_bytes(32)) . "\n"]);
    }

    public function prepareRsa(string $directory, int $keySize): void
    {
        if (!in_array($keySize, self::RSA_KEY_SIZES, true)) {
            throw new RuntimeException(self::UNPREPARED);
        }

        $this->prepare($directory, AccessTokenSigning::Rsa, fn (): array => $this->rsaPair($keySize));
    }

    public function validate(string $directory): void
    {
        try {
            $this->directory($directory);
            $manifest = json_decode($this->read($directory, self::MANIFEST), false, 4, JSON_THROW_ON_ERROR);
            if (!$manifest instanceof stdClass) {
                throw new RuntimeException();
            }
            $fields = get_object_vars($manifest);
            $version = $fields['version'] ?? null;
            if (is_int($version) && $version !== OAuthSecretBundleVersionUnsupported::SUPPORTED_VERSION) {
                throw new OAuthSecretBundleVersionUnsupported($version);
            }
            $signing = is_string($fields['signing'] ?? null) ? AccessTokenSigning::tryFrom($fields['signing']) : null;
            if (count($fields) !== 3 || array_diff(array_keys($fields), ['version', 'signing', 'sha256']) !== []
                || $version !== OAuthSecretBundleVersionUnsupported::SUPPORTED_VERSION
                || $signing === null || !$fields['sha256'] instanceof stdClass
            ) {
                throw new RuntimeException();
            }
            $names = self::files($signing);
            $hashes = get_object_vars($fields['sha256']);
            if (count($hashes) !== count($names) || array_diff(array_keys($hashes), $names) !== []) {
                throw new RuntimeException();
            }
            $files = [];
            foreach ($names as $name) {
                if (!isset($hashes[$name]) || !is_string($hashes[$name])
                    || preg_match('/\A[a-f0-9]{64}\z/D', $hashes[$name]) !== 1
                ) {
                    throw new RuntimeException();
                }
                $contents = $this->read($directory, $name);
                if (!hash_equals($hashes[$name], hash('sha256', $contents))) {
                    throw new RuntimeException();
                }
                $files[$name] = $contents;
            }
            if ($files[self::ENVIRONMENT] !== self::environment($signing, $directory)) {
                throw new RuntimeException();
            }
            match ($signing) {
                // The web server's own key reads the secret: the floor rule, then one tag and its check.
                AccessTokenSigning::Hmac => new HmacAccessTokenSigningKey($directory . '/' . self::SECRET),
                AccessTokenSigning::Rsa => $this->keys($files[self::PRIVATE_KEY], $files[self::PUBLIC_KEY]),
            };
            $this->directory($directory);
            $entries = @scandir($directory);
            $expected = ['.', '..', self::MANIFEST, ...$names];
            sort($expected);
            if ($entries !== $expected) {
                throw new RuntimeException();
            }
        } catch (OAuthSecretBundleVersionUnsupported $unsupported) {
            throw $unsupported;
        } catch (Throwable) {
            throw new RuntimeException('OAuth secret bundle is invalid.');
        }
    }

    /**
     * Creates the bundle directory and writes the mode's key files, its configuration and,
     * last, the manifest, then validates the result.
     *
     * @param Closure(): array<string, string> $keyFiles The mode's key files by name, made once the directory exists
     */
    private function prepare(string $directory, AccessTokenSigning $signing, Closure $keyFiles): void
    {
        try {
            $this->path($directory);
            $parent = dirname($directory);
            clearstatcache(true, $parent);
            $parentStat = @lstat($parent);
            if ($parentStat === false || @realpath($parent) !== $parent
                || ($parentStat['mode'] & 0170000) !== 0040000
                || ($parentStat['mode'] & 0022) !== 0 || $parentStat['uid'] !== posix_geteuid()
                || !@mkdir($directory, 0700) || !@chmod($directory, 0700)
            ) {
                throw new RuntimeException();
            }
            $this->directory($directory);
            $files = [...$keyFiles(), self::ENVIRONMENT => self::environment($signing, $directory)];
            $hashes = [];
            foreach ($files as $name => $contents) {
                $this->write($directory, $name, $contents);
                $hashes[$name] = hash('sha256', $contents);
            }
            // A crash before this exclusive final write leaves an inadmissible bundle.
            $manifest = ['version' => OAuthSecretBundleVersionUnsupported::SUPPORTED_VERSION, 'signing' => $signing->value, 'sha256' => $hashes];
            $this->write($directory, self::MANIFEST, json_encode($manifest, JSON_THROW_ON_ERROR) . "\n");
            $this->validate($directory);
        } catch (Throwable) {
            // Parser/native errors and stack traces may contain private input.
            throw new RuntimeException(self::UNPREPARED);
        }
    }

    /**
     * A new RSA key pair as PEM files, checked before either is written.
     *
     * @return array<string, string>
     */
    private function rsaPair(int $keySize): array
    {
        $rsa = @openssl_pkey_new(['private_key_bits' => $keySize, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($rsa === false || !@openssl_pkey_export($rsa, $private)) {
            throw new RuntimeException();
        }
        $details = @openssl_pkey_get_details($rsa);
        if ($details === false) {
            throw new RuntimeException();
        }
        $this->keys($private, $details['key']);

        return [self::PRIVATE_KEY => $private, self::PUBLIC_KEY => $details['key']];
    }

    /** @return list<string> The files of the mode's bundle besides the manifest */
    private static function files(AccessTokenSigning $signing): array
    {
        return match ($signing) {
            AccessTokenSigning::Hmac => [self::SECRET, self::ENVIRONMENT],
            AccessTokenSigning::Rsa => [self::PRIVATE_KEY, self::PUBLIC_KEY, self::ENVIRONMENT],
        };
    }

    private function path(string $directory): void
    {
        if (!function_exists('posix_geteuid') || strlen($directory) > 1024
            || preg_match('~\A/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\z~D', $directory) !== 1
            || preg_match('~(?:\A|/)\.{1,2}(?:/|\z)~', $directory) !== 0
        ) {
            throw new RuntimeException();
        }
    }

    private function directory(string $directory): void
    {
        $this->path($directory);
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        $parent = dirname($directory);
        clearstatcache(true, $parent);
        $parentStat = @lstat($parent);
        if ($stat === false || @realpath($directory) !== $directory || ($stat['mode'] & 0170000) !== 0040000
            || ($stat['mode'] & 07777) !== 0700 || $stat['uid'] !== posix_geteuid()
            || $parentStat === false || @realpath($parent) !== $parent
            || ($parentStat['mode'] & 0170000) !== 0040000 || ($parentStat['mode'] & 0022) !== 0
            || $parentStat['uid'] !== posix_geteuid()
        ) {
            throw new RuntimeException();
        }
    }

    private function write(string $directory, string $name, #[SensitiveParameter] string $contents): void
    {
        $this->directory($directory);
        if (strlen($contents) > self::MAX_BYTES) {
            throw new RuntimeException();
        }
        $file = @fopen($directory . '/' . $name, 'x+b');
        if ($file === false) {
            throw new RuntimeException();
        }
        try {
            if (!@chmod($directory . '/' . $name, 0600)
                || @fwrite($file, $contents) !== strlen($contents) || !@fflush($file) || !@fsync($file)
            ) {
                throw new RuntimeException();
            }
            $stat = fstat($file);
            if ($stat === false || !$this->privateFile($stat) || $stat['size'] !== strlen($contents)) {
                throw new RuntimeException();
            }
        } finally {
            fclose($file);
        }
        if ($this->read($directory, $name) !== $contents) {
            throw new RuntimeException();
        }
    }

    private function read(string $directory, string $name): string
    {
        $this->directory($directory);
        $path = $directory . '/' . $name;
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before === false || @realpath($path) !== $path || !$this->privateFile($before)) {
            throw new RuntimeException();
        }
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException();
        }
        try {
            $opened = fstat($file);
            if ($opened === false || !$this->privateFile($opened) || !$this->sameFile($before, $opened)) {
                throw new RuntimeException();
            }
            $contents = @stream_get_contents($file, self::MAX_BYTES + 1);
            $after = fstat($file);
            clearstatcache(true, $path);
            $current = @lstat($path);
            if ($contents === false || strlen($contents) > self::MAX_BYTES || $after === false || $current === false
                || !$this->privateFile($after) || !$this->privateFile($current)
                || !$this->sameFile($opened, $after) || !$this->sameFile($after, $current)
                || strlen($contents) !== $after['size'] || $opened['size'] !== $after['size']
                || @realpath($path) !== $path
            ) {
                throw new RuntimeException();
            }
            return $contents;
        } finally {
            fclose($file);
        }
    }

    /** @param array<int|string,int> $stat */
    private function privateFile(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0100000 && ($stat['mode'] & 07777) === 0600
            && $stat['uid'] === posix_geteuid() && $stat['size'] <= self::MAX_BYTES;
    }

    /**
     * @param array<int|string,int> $left
     * @param array<int|string,int> $right
     */
    private function sameFile(array $left, array $right): bool
    {
        return $left['dev'] === $right['dev'] && $left['ino'] === $right['ino'];
    }

    private function keys(#[SensitiveParameter] string $private, string $public): void
    {
        $privateKey = @openssl_pkey_get_private($private);
        $publicKey = @openssl_pkey_get_public($public);
        if ($privateKey === false || $publicKey === false) {
            throw new RuntimeException();
        }
        $details = @openssl_pkey_get_details($privateKey);
        $challenge = random_bytes(32);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || !in_array($details['bits'], [2048, 4096], true)
            || !@openssl_sign($challenge, $signature, $privateKey, OPENSSL_ALGO_SHA256)
            || @openssl_verify($challenge, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1
        ) {
            throw new RuntimeException();
        }
    }

    /** The configuration lines that select the mode and name the bundle's key files. */
    private static function environment(AccessTokenSigning $signing, string $directory): string
    {
        return 'OAUTH_ACCESS_TOKEN_SIGNING=' . $signing->value . "\n" . match ($signing) {
            AccessTokenSigning::Hmac => 'OAUTH_ACCESS_TOKEN_SECRET_PATH=' . $directory . '/' . self::SECRET . "\n",
            AccessTokenSigning::Rsa => 'OAUTH_PRIVATE_KEY_PATH=' . $directory . '/' . self::PRIVATE_KEY . "\n"
                . 'OAUTH_PUBLIC_KEY_PATH=' . $directory . '/' . self::PUBLIC_KEY . "\n",
        };
    }
}
