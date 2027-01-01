<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigningKey;
use App\Auth\Infrastructure\Swoole\AccessTokenSigningKeyStartupCheck;
use App\Kernel;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

final class OAuthProductionConfigurationTest extends TestCase
{
    /** Generated once per class; each test writes it to its own directory. */
    private static OpenSSLAsymmetricKey|false|null $rsa = null;
    /**
     * The compiled container, which reads the environment when it is used. A process keeps the code of each one that it has
     * loaded, and five of them with their coverage need more memory than a test process may have.
     */
    private static string $cache;
    private string $directory;
    /** @var list<OAuthProductionConfigurationKernel> */
    private array $kernels = [];
    /** @var array<string,array{server: mixed,serverExists: bool,env: mixed,envExists: bool,process: string|false}> */
    private array $previousEnvironment = [];

    public static function setUpBeforeClass(): void
    {
        self::$cache = sys_get_temp_dir() . '/baander-oauth-prod-cache-' . (random_bytes(8) |> bin2hex(...));
    }

    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::$cache);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-oauth-prod-' . (random_bytes(8) |> bin2hex(...));
        self::assertTrue(mkdir($this->directory, 0700));
        $rsa = self::$rsa ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($rsa);
        self::assertTrue(openssl_pkey_export_to_file($rsa, $this->directory . '/private.pem'));
        $details = openssl_pkey_get_details($rsa);
        self::assertIsArray($details);
        self::assertSame(strlen($details['key']), file_put_contents($this->directory . '/public.pem', $details['key']));
        self::assertTrue(chmod($this->directory . '/private.pem', 0600));
        self::assertTrue(chmod($this->directory . '/public.pem', 0600));
        $this->environment('OAUTH_PRIVATE_KEY_PATH', $this->directory . '/private.pem');
        $this->environment('OAUTH_PUBLIC_KEY_PATH', $this->directory . '/public.pem');
        // The test is about the RSA key paths, which only the rsa mode reads.
        $this->environment('OAUTH_ACCESS_TOKEN_SIGNING', 'rsa');
        // Kernel environment, rather than this ambient value, must govern admission.
        $this->environment('APP_ENV', 'test');
        $this->environment('DATABASE_URL', 'postgresql://worker:private-database-password-of-this-test@db.baander.app/unused?serverVersion=18&charset=utf8');
        $this->environment('REDIS_URL', 'redis://baander:private-redis-password-of-this-test-only@redis.baander.app:6379');
        $this->environment('APP_URL', 'https://baander.app');
    }

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }
        foreach ($this->previousEnvironment as $name => $previous) {
            if ($previous['serverExists']) {
                $_SERVER[$name] = $previous['server'];
            } else {
                unset($_SERVER[$name]);
            }
            if ($previous['envExists']) {
                $_ENV[$name] = $previous['env'];
            } else {
                unset($_ENV[$name]);
            }
            putenv($previous['process'] === false ? $name : $name . '=' . $previous['process']);
        }
        new Filesystem()->remove($this->directory);
    }

    public function testIndependentProductionContainersResolveExternalKeyPaths(): void
    {
        $first = $this->kernel();
        $second = $this->kernel();
        self::assertNotSame($first->getContainer(), $second->getContainer());
        foreach ([$first, $second] as $kernel) {
            $container = $kernel->getContainer();
            self::assertSame('prod', $container->getParameter('kernel.environment'));
            self::assertSame('test', $_SERVER['APP_ENV']);
            self::assertSame($this->directory . '/private.pem', $container->getParameter('auth.private_key_path'));
            self::assertSame($this->directory . '/public.pem', $container->getParameter('auth.public_key_path'));
            $signingKey = $container->get('oauth.production.signing_key');
            self::assertInstanceOf(AccessTokenSigningKey::class, $signingKey);
            self::assertCount(1, $signingKey->publicJwks(), 'The key pair at the external paths was read.');
        }
    }

    public function testAbsentPathEnvironmentPreservesProjectDefaultsWithoutOpeningRealKeys(): void
    {
        $this->environment('OAUTH_PRIVATE_KEY_PATH', null);
        $this->environment('OAUTH_PUBLIC_KEY_PATH', null);
        $container = $this->kernel()->getContainer();
        $root = dirname(__DIR__, 2);
        self::assertSame($root . '/config/secrets/oauth/private.key', $container->getParameter('auth.private_key_path'));
        self::assertSame($root . '/config/secrets/oauth/public.key', $container->getParameter('auth.public_key_path'));
    }

    /**
     * The test environment's access token secret is public in the repository, and the release
     * image keeps the test fixtures, so a production web server refuses to start on it.
     */
    public function testAProductionWebServerDoesNotStartOnTheCommittedTestSecret(): void
    {
        $committed = dirname(__DIR__, 2) . '/tests/Fixtures/Auth/access-token.secret';
        $this->environment('OAUTH_ACCESS_TOKEN_SIGNING', 'hmac');
        $this->environment('OAUTH_ACCESS_TOKEN_SECRET_PATH', $committed);
        $check = $this->kernel()->getContainer()->get('oauth.production.start_check');
        self::assertInstanceOf(AccessTokenSigningKeyStartupCheck::class, $check);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('The access token secret file "%s" holds a secret the repository commits.', $committed));

        $check->boot();
    }

    public function testAProductionWebServerStartsOnAGeneratedSecret(): void
    {
        $secret = $this->directory . '/access-token.secret';
        self::assertSame(65, file_put_contents($secret, bin2hex(random_bytes(32)) . "\n"));
        $this->environment('OAUTH_ACCESS_TOKEN_SIGNING', 'hmac');
        $this->environment('OAUTH_ACCESS_TOKEN_SECRET_PATH', $secret);
        $check = $this->kernel()->getContainer()->get('oauth.production.start_check');
        self::assertInstanceOf(AccessTokenSigningKeyStartupCheck::class, $check);

        $check->boot();

        $this->addToAssertionCount(1);
    }

    private function kernel(): OAuthProductionConfigurationKernel
    {
        $kernel = new OAuthProductionConfigurationKernel(self::$cache, $this->directory . '/log-' . count($this->kernels));
        $this->kernels[] = $kernel;
        $kernel->boot();
        return $kernel;
    }

    private function environment(string $name, ?string $value): void
    {
        if (!array_key_exists($name, $this->previousEnvironment)) {
            $this->previousEnvironment[$name] = [
                'server' => $_SERVER[$name] ?? null, 'serverExists' => array_key_exists($name, $_SERVER),
                'env' => $_ENV[$name] ?? null, 'envExists' => array_key_exists($name, $_ENV), 'process' => getenv($name),
            ];
        }
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name . '=' . $value);
        }
    }
}

/** Actual application configuration and compiler passes, with isolated disk state. */
final class OAuthProductionConfigurationKernel extends Kernel
{
    public function __construct(private readonly string $cacheDirectory, private readonly string $logDirectory)
    {
        parent::__construct('prod', false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->cacheDirectory;
    }

    public function getLogDir(): string
    {
        return $this->logDirectory;
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->setAlias('oauth.production.signing_key', AccessTokenSigningKey::class)->setPublic(true);
        $container->setAlias('oauth.production.start_check', AccessTokenSigningKeyStartupCheck::class)->setPublic(true);
    }
}
