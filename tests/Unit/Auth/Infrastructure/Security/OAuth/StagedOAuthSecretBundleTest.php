<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\DTO\AccessTokenClaims;
use App\Auth\Application\Exception\OAuthSecretBundleVersionUnsupported;
use App\Auth\Infrastructure\Security\OAuth\HmacAccessTokenSigningKey;
use App\Auth\Infrastructure\Security\OAuth\StagedOAuthSecretBundle;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class StagedOAuthSecretBundleTest extends TestCase
{
    private string $directory;
    private StagedOAuthSecretBundle $bundles;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-oauth-bundle-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->bundles = new StagedOAuthSecretBundle();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[DataProvider('keySizes')]
    public function testPreparationPublishesACompletePrivateBundleWithoutChangingActiveFiles(int $size): void
    {
        $active = $this->directory . '/active.key';
        self::assertSame(17, file_put_contents($active, 'active-key-marker'));
        $bundle = $this->prepare($size);
        self::assertSame('active-key-marker', file_get_contents($active));
        self::assertSame(0700, fileperms($bundle) & 07777);
        self::assertSame(posix_geteuid(), fileowner($bundle));
        foreach (['private.key', 'public.key', 'oauth.env', 'manifest.json'] as $name) {
            self::assertSame(0600, fileperms($bundle . '/' . $name) & 07777);
            self::assertSame(posix_geteuid(), fileowner($bundle . '/' . $name));
        }
        $private = openssl_pkey_get_private($this->read($bundle . '/private.key'));
        self::assertNotFalse($private);
        $details = openssl_pkey_get_details($private);
        self::assertIsArray($details);
        self::assertSame($size, $details['bits']);
        self::assertSame($details['key'], $this->read($bundle . '/public.key'));
        self::assertSame(
            "OAUTH_ACCESS_TOKEN_SIGNING=rsa\n"
            . 'OAUTH_PRIVATE_KEY_PATH=' . $bundle . "/private.key\n"
            . 'OAUTH_PUBLIC_KEY_PATH=' . $bundle . "/public.key\n",
            $this->read($bundle . '/oauth.env'),
        );
        self::assertSame(['version' => 2, 'signing' => 'rsa'], array_intersect_key($this->manifest($bundle), ['version' => 0, 'signing' => 0]));
        $this->bundles->validate($bundle);
    }

    /** @return iterable<string,array{int}> */
    public static function keySizes(): iterable
    {
        yield '2048 bits' => [2048];
        yield '4096 bits' => [4096];
    }

    /**
     * The default mode's bundle holds one secret of 256 bits, which the web server's own key
     * accepts, and the configuration that selects it.
     */
    public function testAnHmacBundleHoldsASecretThatTagsAccessTokensAndTheConfigurationThatSelectsIt(): void
    {
        $bundle = $this->directory . '/bundle';

        $this->bundles->prepareHmac($bundle);

        self::assertSame(['access-token.secret', 'manifest.json', 'oauth.env'], $this->entries($bundle));
        foreach (['access-token.secret', 'oauth.env', 'manifest.json'] as $name) {
            self::assertSame(0600, fileperms($bundle . '/' . $name) & 07777);
        }
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\n\z/', $this->read($bundle . '/access-token.secret'));
        self::assertSame(
            "OAUTH_ACCESS_TOKEN_SIGNING=hmac\n"
            . 'OAUTH_ACCESS_TOKEN_SECRET_PATH=' . $bundle . "/access-token.secret\n",
            $this->read($bundle . '/oauth.env'),
        );
        self::assertSame(['version' => 2, 'signing' => 'hmac'], array_intersect_key($this->manifest($bundle), ['version' => 0, 'signing' => 0]));
        $key = new HmacAccessTokenSigningKey($bundle . '/access-token.secret');
        $tokenId = bin2hex(random_bytes(20));
        self::assertSame($tokenId, $key->tokenIdOf($key->sign(new AccessTokenClaims(
            issuer: 'https://baander.app',
            tokenId: $tokenId,
            subject: 'listener-public-id',
            clientId: 'client-public-id',
            scopes: [],
            expiresAt: new DateTimeImmutable('+10 minutes'),
        ))));
        $this->bundles->validate($bundle);
    }

    public function testTwoHmacBundlesHoldDifferentSecrets(): void
    {
        $this->bundles->prepareHmac($this->directory . '/first');
        $this->bundles->prepareHmac($this->directory . '/second');

        self::assertNotSame($this->read($this->directory . '/first/access-token.secret'), $this->read($this->directory . '/second/access-token.secret'));
    }

    /**
     * A bundle the previous release staged holds an RSA pair and a configuration without the
     * signing mode. It is refused by its version, so the operator knows to stage a new one.
     */
    public function testABundleOfManifestVersion1IsRefusedWithAMessageNamingTheVersion(): void
    {
        $bundle = $this->directory . '/staged-before';
        self::assertTrue(mkdir($bundle, 0700));
        $rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($rsa);
        self::assertTrue(openssl_pkey_export($rsa, $private));
        $details = openssl_pkey_get_details($rsa);
        self::assertIsArray($details);
        $files = [
            'private.key' => $private,
            'public.key' => $details['key'],
            'oauth.env' => 'OAUTH_PRIVATE_KEY_PATH=' . $bundle . "/private.key\n" . 'OAUTH_PUBLIC_KEY_PATH=' . $bundle . "/public.key\n",
        ];
        $hashes = array_map(static fn (string $contents): string => hash('sha256', $contents), $files);
        $files['manifest.json'] = json_encode(['version' => 1, 'sha256' => $hashes], JSON_THROW_ON_ERROR) . "\n";
        foreach ($files as $name => $contents) {
            self::assertSame(strlen($contents), file_put_contents($bundle . '/' . $name, $contents));
            self::assertTrue(chmod($bundle . '/' . $name, 0600));
        }

        try {
            $this->bundles->validate($bundle);
            self::fail('A bundle of manifest version 1 must not be read.');
        } catch (OAuthSecretBundleVersionUnsupported $refusal) {
            self::assertSame(1, $refusal->version);
            self::assertStringContainsString('manifest version 1', $refusal->getMessage());
            self::assertStringNotContainsString('PRIVATE KEY', $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function otherVersions(): iterable
    {
        yield 'version 3' => ['{"version":3,"signing":"hmac","sha256":{}}', 3];
        yield 'version 0' => ['{"version":0}', 0];
    }

    #[DataProvider('otherVersions')]
    public function testAManifestOfAnotherVersionIsRefusedByItsVersion(string $document, int $version): void
    {
        $bundle = $this->prepare();
        self::assertSame(strlen($document), file_put_contents($bundle . '/manifest.json', $document));

        $this->expectException(OAuthSecretBundleVersionUnsupported::class);
        $this->expectExceptionMessage('manifest version ' . $version);

        $this->bundles->validate($bundle);
    }

    #[DataProvider('invalidSizes')]
    public function testInvalidSizesCreateNoDirectory(int $size): void
    {
        $bundle = $this->directory . '/bundle';
        $this->assertRejected(fn () => $this->bundles->prepareRsa($bundle, $size), 'OAuth secret bundle could not be prepared.');
        self::assertDirectoryDoesNotExist($bundle);
    }

    /** @return iterable<string,array{int}> */
    public static function invalidSizes(): iterable
    {
        yield 'zero' => [0];
        yield 'too small' => [1024];
        yield 'unsupported' => [3072];
        yield 'too large' => [8192];
    }

    #[DataProvider('invalidPaths')]
    public function testInvalidPathsCreateNoBundle(string $suffix): void
    {
        $path = $suffix === 'relative' ? 'relative' : $this->directory . '/' . $suffix;
        $this->assertRejected(fn () => $this->bundles->prepareRsa($path, 2048), 'OAuth secret bundle could not be prepared.');
        $this->assertRejected(fn () => $this->bundles->prepareHmac($path), 'OAuth secret bundle could not be prepared.');
        self::assertDirectoryDoesNotExist($this->directory . '/bundle');
    }

    /** @return iterable<string,array{string}> */
    public static function invalidPaths(): iterable
    {
        yield 'relative' => ['relative'];
        yield 'parent traversal' => ['../bundle'];
        yield 'dot component' => ['./bundle'];
        yield 'duplicate slash' => ['/bundle'];
        yield 'trailing slash' => ['bundle/'];
        yield 'space' => ['bundle with space'];
        yield 'dotenv injection' => ["bundle\nAPP_SECRET=private-secret"];
        yield 'NUL' => ["bundle\0"];
        yield 'oversized' => [str_repeat('b', 1025)];
        yield 'missing parent' => ['missing/bundle'];
    }

    public function testPreparationRefusesWritableOrSymlinkedParents(): void
    {
        self::assertTrue(chmod($this->directory, 0777));
        $this->assertRejected(fn () => $this->bundles->prepareRsa($this->directory . '/bundle', 2048), 'OAuth secret bundle could not be prepared.');
        $this->assertRejected(fn () => $this->bundles->prepareHmac($this->directory . '/bundle'), 'OAuth secret bundle could not be prepared.');
        self::assertTrue(chmod($this->directory, 0700));
        self::assertTrue(symlink($this->directory, $this->directory . '/parent-link'));
        $this->assertRejected(fn () => $this->bundles->prepareRsa($this->directory . '/parent-link/bundle', 2048), 'OAuth secret bundle could not be prepared.');
        self::assertDirectoryDoesNotExist($this->directory . '/bundle');
    }

    public function testExistingCompleteAndPartialBundlesAreNeverOverwritten(): void
    {
        $bundle = $this->prepare();
        $before = $this->read($bundle . '/manifest.json');
        $this->assertRejected(fn () => $this->bundles->prepareRsa($bundle, 4096), 'OAuth secret bundle could not be prepared.');
        $this->assertRejected(fn () => $this->bundles->prepareHmac($bundle), 'OAuth secret bundle could not be prepared.');
        self::assertSame($before, $this->read($bundle . '/manifest.json'));
        $this->bundles->validate($bundle);
        $partial = $this->directory . '/partial';
        self::assertTrue(mkdir($partial, 0700));
        self::assertSame(14, file_put_contents($partial . '/access-token.secret', 'partial-marker'));
        self::assertTrue(chmod($partial . '/access-token.secret', 0600));
        $this->assertRejected(fn () => $this->bundles->prepareHmac($partial), 'OAuth secret bundle could not be prepared.');
        $this->assertRejected(fn () => $this->bundles->validate($partial));
        self::assertSame('partial-marker', $this->read($partial . '/access-token.secret'));
    }

    #[DataProvider('permissionChanges')]
    public function testValidationRejectsPermissionChanges(string $signing, string $name, int $mode): void
    {
        $bundle = $this->prepare(signing: $signing);
        $path = $name === '' ? $bundle : $bundle . '/' . $name;
        self::assertTrue(chmod($path, $mode));
        $this->assertRejected(fn () => $this->bundles->validate($bundle));
    }

    /** @return iterable<string,array{string,string,int}> */
    public static function permissionChanges(): iterable
    {
        yield 'readable directory' => ['rsa', '', 0755];
        foreach (['rsa' => ['private.key', 'public.key', 'oauth.env', 'manifest.json'], 'hmac' => ['access-token.secret', 'oauth.env', 'manifest.json']] as $signing => $names) {
            foreach ($names as $name) {
                yield $signing . ' ' . $name . ' readable' => [$signing, $name, 0644];
                yield $signing . ' ' . $name . ' executable' => [$signing, $name, 0700];
            }
        }
    }

    public function testValidationRejectsChangedOwnerWhenOwnershipCanBeChanged(): void
    {
        $bundle = $this->prepare();
        if (posix_geteuid() === 0) {
            self::assertTrue(chown($bundle . '/private.key', 12345));
            $this->assertRejected(fn () => $this->bundles->validate($bundle));
        } else {
            // /tmp is deliberately owned by another user and cannot be a prepare parent.
            $this->assertRejected(fn () => $this->bundles->prepareRsa('/tmp/baander-oauth-unowned-' . bin2hex(random_bytes(8)), 2048), 'OAuth secret bundle could not be prepared.');
        }
    }

    public function testHashMismatchSymlinksMissingAndExtraFilesAreRejected(): void
    {
        $bundle = $this->prepare();
        $original = $this->read($bundle . '/public.key');
        self::assertSame(7, file_put_contents($bundle . '/public.key', 'changed'));
        $this->assertRejected(fn () => $this->bundles->validate($bundle));
        self::assertTrue(unlink($bundle . '/public.key'));
        self::assertSame(strlen($original), file_put_contents($this->directory . '/external-public.key', $original));
        self::assertTrue(chmod($this->directory . '/external-public.key', 0600));
        self::assertTrue(symlink($this->directory . '/external-public.key', $bundle . '/public.key'));
        $this->assertRejected(fn () => $this->bundles->validate($bundle));
        self::assertTrue(unlink($bundle . '/public.key'));
        $this->assertRejected(fn () => $this->bundles->validate($bundle));
        self::assertSame(strlen($original), file_put_contents($bundle . '/public.key', $original));
        self::assertTrue(chmod($bundle . '/public.key', 0600));
        self::assertSame(5, file_put_contents($bundle . '/extra', 'extra'));
        $this->assertRejected(fn () => $this->bundles->validate($bundle));
    }

    public function testValidHashesCannotAdmitMismatchedKeysOrAlteredEnvironment(): void
    {
        $first = $this->prepare();
        $second = $this->directory . '/other';
        $this->bundles->prepareRsa($second, 2048);
        $original = $this->read($first . '/public.key');
        $this->replaceAndRehash($first, 'public.key', $this->read($second . '/public.key'));
        $this->assertRejected(fn () => $this->bundles->validate($first));
        $this->replaceAndRehash($first, 'public.key', $original);
        $originalEnvironment = $this->read($first . '/oauth.env');
        foreach ([
            $originalEnvironment . "APP_SECRET=private-secret\n",
            str_replace($first, $second, $originalEnvironment),
            str_replace('OAUTH_ACCESS_TOKEN_SIGNING=rsa', 'OAUTH_ACCESS_TOKEN_SIGNING=hmac', $originalEnvironment),
            substr($originalEnvironment, strlen("OAUTH_ACCESS_TOKEN_SIGNING=rsa\n")),
        ] as $environment) {
            $this->replaceAndRehash($first, 'oauth.env', $environment);
            $this->assertRejected(fn () => $this->bundles->validate($first));
        }
        $this->replaceAndRehash($first, 'oauth.env', $originalEnvironment);
        $this->replaceAndRehash($first, 'private.key', "private-secret\n");
        $this->assertRejected(fn () => $this->bundles->validate($first));
    }

    /** @return iterable<string, array{string}> */
    public static function secretsBelowTheFloor(): iterable
    {
        yield '32 hexadecimal characters' => [str_repeat('ab', 16) . "\n"];
        yield 'empty' => [''];
        yield 'not an encoding' => ["private-secret is no hexadecimal or base64\n"];
    }

    #[DataProvider('secretsBelowTheFloor')]
    public function testValidHashesCannotAdmitASecretBelow256Bits(string $secret): void
    {
        $bundle = $this->prepare(signing: 'hmac');

        $this->replaceAndRehash($bundle, 'access-token.secret', $secret);

        $this->assertRejected(fn () => $this->bundles->validate($bundle));
    }

    public function testValidHashesCannotAdmitAnHmacEnvironmentThatSelectsAnotherMode(): void
    {
        $bundle = $this->prepare(signing: 'hmac');
        $environment = $this->read($bundle . '/oauth.env');

        $this->replaceAndRehash($bundle, 'oauth.env', str_replace('OAUTH_ACCESS_TOKEN_SIGNING=hmac', 'OAUTH_ACCESS_TOKEN_SIGNING=rsa', $environment));

        $this->assertRejected(fn () => $this->bundles->validate($bundle));
    }

    #[DataProvider('invalidManifests')]
    public function testMalformedOrNoncanonicalManifestsAreRejected(string $document): void
    {
        $bundle = $this->prepare();
        self::assertSame(strlen($document), file_put_contents($bundle . '/manifest.json', $document));
        $this->assertRejected(fn () => $this->bundles->validate($bundle));
    }

    /** @return iterable<string,array{string}> */
    public static function invalidManifests(): iterable
    {
        yield 'malformed' => ['{'];
        yield 'array' => ['[]'];
        yield 'unknown field' => ['{"version":2,"signing":"rsa","sha256":{},"secret":"private-secret"}'];
        yield 'noninteger version' => ['{"version":"2","signing":"rsa","sha256":{}}'];
        yield 'no signing mode' => ['{"version":2,"sha256":{}}'];
        yield 'unknown signing mode' => ['{"version":2,"signing":"none","sha256":{}}'];
        yield 'missing hashes' => ['{"version":2,"signing":"rsa","sha256":{}}'];
        yield 'oversized' => [str_repeat(' ', 8193)];
        yield 'excess depth' => ['{"version":2,"signing":"rsa","sha256":{"private.key":[[[[[]]]]]}}'];
    }

    /** A manifest whose mode names the other form's files admits neither form. */
    public function testAManifestThatNamesTheOtherModeIsRejected(): void
    {
        $bundle = $this->prepare();
        $manifest = $this->manifest($bundle);
        $manifest['signing'] = 'hmac';
        $json = json_encode($manifest, JSON_THROW_ON_ERROR);
        self::assertSame(strlen($json), file_put_contents($bundle . '/manifest.json', $json));

        $this->assertRejected(fn () => $this->bundles->validate($bundle));
    }

    private function prepare(int $size = 2048, string $signing = 'rsa'): string
    {
        $bundle = $this->directory . '/bundle';
        if ($signing === 'hmac') {
            $this->bundles->prepareHmac($bundle);
        } else {
            $this->bundles->prepareRsa($bundle, $size);
        }

        return $bundle;
    }

    private function read(string $path): string
    {
        $value = file_get_contents($path);
        self::assertIsString($value);
        return $value;
    }

    /** @return array<string, mixed> */
    private function manifest(string $bundle): array
    {
        $manifest = json_decode($this->read($bundle . '/manifest.json'), true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);

        return $manifest;
    }

    /** @return list<string> */
    private function entries(string $bundle): array
    {
        $entries = scandir($bundle);
        self::assertIsArray($entries);

        return array_values(array_diff($entries, ['.', '..']));
    }

    private function replaceAndRehash(string $bundle, string $name, string $contents): void
    {
        self::assertSame(strlen($contents), file_put_contents($bundle . '/' . $name, $contents));
        $manifest = $this->manifest($bundle);
        $manifest['sha256'][$name] = hash('sha256', $contents);
        $json = json_encode($manifest, JSON_THROW_ON_ERROR);
        self::assertSame(strlen($json), file_put_contents($bundle . '/manifest.json', $json));
    }

    /** @param callable():void $operation */
    private function assertRejected(callable $operation, string $message = 'OAuth secret bundle is invalid.'): void
    {
        try {
            $operation();
            self::fail('Invalid OAuth secret bundle was admitted.');
        } catch (RuntimeException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('private-secret', $error->getMessage());
        }
    }
}
