<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Infrastructure\Swoole\AccessTokenSigningKeyStartupCheck;
use App\Tests\Fixtures\Auth\FirstPartyOAuthClient;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use Baander\Core\Secrets;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

/**
 * Access tokens through the API firewall in each signing mode, and across a restart that
 * changes the mode or the secret.
 *
 * Every request here carries a real access token under the DPoP scheme, so the production
 * authenticator and the DPoP binding check answer it. A test names the signing settings it
 * runs under and restarts the kernel on them, as a restarted instance reads them.
 */
final class AccessTokenSigningTest extends RateLimitTestCase
{
    private const string ORIGIN = 'https://baander.app';
    private const string IP = '198.18.44.7';
    private const string PASSWORD = 'password123';
    private const array SETTINGS = [
        'OAUTH_ACCESS_TOKEN_SIGNING',
        'OAUTH_ACCESS_TOKEN_SECRET_PATH',
        'OAUTH_PRIVATE_KEY_PATH',
        'OAUTH_PUBLIC_KEY_PATH',
    ];

    private SignedDpopProof $key;
    /** @var array<string, array{server: ?string, env: ?string, process: string|false}> */
    private array $ambient = [];
    /** @var list<string> */
    private array $files = [];
    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->ambient[$name] = ['server' => $_SERVER[$name] ?? null, 'env' => $_ENV[$name] ?? null, 'process' => getenv($name)];
        }
        // The default mode is the one an instance runs in when nothing selects another.
        self::set('OAUTH_ACCESS_TOKEN_SIGNING', null);

        parent::setUp();

        $this->key = new SignedDpopProof();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->ambient as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            if ($value['server'] !== null) {
                $_SERVER[$name] = $value['server'];
            }
            if ($value['env'] !== null) {
                $_ENV[$name] = $value['env'];
            }
            putenv($value['process'] === false ? $name : $name . '=' . $value['process']);
        }
        array_map(unlink(...), $this->files);
        new Filesystem()->remove($this->directories);
    }

    public function testASignInIssuesAnHmacTaggedTokenThatAuthenticatesRefreshesAndIsRevoked(): void
    {
        $email = $this->registeredEmail();

        $tokens = $this->signIn($email);

        self::assertSame(['alg' => 'HS256', 'typ' => 'at+jwt'], self::header($tokens['accessToken']));
        self::assertSame($email, $this->profile($tokens['accessToken'])['email'] ?? null);

        $refreshed = $this->refresh($tokens['refreshToken']);

        self::assertSame(['alg' => 'HS256', 'typ' => 'at+jwt'], self::header($refreshed['accessToken']));
        self::assertSame($email, $this->profile($refreshed['accessToken'])['email'] ?? null);

        $revocation = $this->api('POST', '/api/oauth/revoke', $refreshed['accessToken'], ['token' => $refreshed['accessToken'], 'tokenTypeHint' => 'access_token']);

        self::assertSame(Response::HTTP_OK, $revocation->getStatusCode(), (string) $revocation->getContent());
        $this->assertInvalidToken($this->api('GET', '/api/auth/me', $refreshed['accessToken']));
    }

    /** The token is bound to the key that signed in: it needs that key's proof on every request. */
    public function testAnHmacTaggedTokenIsRefusedWithoutAProofOfItsKey(): void
    {
        $tokens = $this->signIn($this->registeredEmail());
        self::assertSame('HS256', self::header($tokens['accessToken'])['alg'] ?? null);
        $uri = self::ORIGIN . '/api/auth/me';

        $withoutProof = $this->send('GET', '/api/auth/me', ['HTTP_AUTHORIZATION' => 'DPoP ' . $tokens['accessToken']]);
        $withAnotherKeysProof = $this->send('GET', '/api/auth/me', [
            'HTTP_AUTHORIZATION' => 'DPoP ' . $tokens['accessToken'],
            'HTTP_DPOP' => new SignedDpopProof()->create('GET', $uri, $tokens['accessToken']),
        ]);
        $asBearer = $this->send('GET', '/api/auth/me', ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['accessToken']]);

        self::assertSame(Response::HTTP_FORBIDDEN, $withoutProof->getStatusCode(), (string) $withoutProof->getContent());
        self::assertSame(Response::HTTP_FORBIDDEN, $withAnotherKeysProof->getStatusCode(), (string) $withAnotherKeysProof->getContent());
        $this->assertInvalidToken($asBearer);
    }

    public function testTheDefaultModePublishesNoKeyAndKeepsTheKeySetAddress(): void
    {
        $keys = $this->send('GET', '/.well-known/jwks.json');
        $metadata = $this->send('GET', '/.well-known/oauth-authorization-server');

        self::assertSame(Response::HTTP_OK, $keys->getStatusCode(), (string) $keys->getContent());
        self::assertSame(['keys' => []], self::json($keys));
        self::assertSame(Response::HTTP_OK, $metadata->getStatusCode(), (string) $metadata->getContent());
        self::assertStringEndsWith('/.well-known/jwks.json', self::json($metadata)['jwks_uri'] ?? '');
    }

    /**
     * An instance that signed with its RSA key pair restarts with nothing selecting a mode. Its
     * browsers hold RSA-signed access tokens: the next API call is refused, the refresh succeeds,
     * and the session continues on an HMAC-tagged token.
     */
    public function testASessionOfAnRsaSigningInstanceContinuesByRefreshingAfterItRestartsInTheDefaultMode(): void
    {
        $email = $this->registeredEmail();
        $this->restartOn(['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa', ...$this->rsaKeyPair()]);
        $before = $this->signIn($email);
        self::assertSame('RS256', self::header($before['accessToken'])['alg'] ?? null);
        self::assertSame($email, $this->profile($before['accessToken'])['email'] ?? null);

        $this->restartOn(['OAUTH_ACCESS_TOKEN_SIGNING' => null]);

        $this->assertInvalidToken($this->api('GET', '/api/auth/me', $before['accessToken']));
        $after = $this->refresh($before['refreshToken']);
        self::assertSame(['alg' => 'HS256', 'typ' => 'at+jwt'], self::header($after['accessToken']));
        self::assertSame($email, $this->profile($after['accessToken'])['email'] ?? null);
    }

    public function testAfterTheSecretChangesAnOldTokenIsRefusedRevokesNothingAndTheSessionContinuesByRefreshing(): void
    {
        $email = $this->registeredEmail();
        $before = $this->signIn($email);

        $this->restartOn(['OAUTH_ACCESS_TOKEN_SECRET_PATH' => $this->file(bin2hex(random_bytes(32)) . "\n")]);

        $this->assertInvalidToken($this->api('GET', '/api/auth/me', $before['accessToken']));
        $after = $this->refresh($before['refreshToken']);
        self::assertSame($email, $this->profile($after['accessToken'])['email'] ?? null);

        $revocation = $this->api('POST', '/api/oauth/revoke', $after['accessToken'], ['token' => $before['accessToken'], 'tokenTypeHint' => 'access_token']);

        self::assertSame(Response::HTTP_OK, $revocation->getStatusCode(), (string) $revocation->getContent());
        self::assertSame($email, $this->profile($after['accessToken'])['email'] ?? null, 'A token the current secret did not tag is an unknown token: the session it belonged to stays.');
    }

    /** With RSA signing selected, tokens name the published key and the key set holds it. */
    public function testAnRsaSigningInstancePublishesTheKeyItsTokensName(): void
    {
        $this->restartOn(['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa', ...$this->rsaKeyPair()]);

        $tokens = $this->signIn($this->registeredEmail());
        $header = self::header($tokens['accessToken']);
        $keys = self::json($this->send('GET', '/.well-known/jwks.json'))['keys'] ?? null;

        self::assertSame('RS256', $header['alg'] ?? null);
        self::assertIsArray($keys);
        self::assertCount(1, $keys);
        self::assertSame(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $header['kid'] ?? null], array_intersect_key($keys[0], ['kty' => 0, 'use' => 0, 'alg' => 0, 'kid' => 0]));
    }

    /**
     * A token copied from one the server just accepted, with one change, is refused in RSA
     * mode: an HMAC tag keyed with the public key's text, which anyone can read from the key
     * set, no signature, no issuer, or another issuer. The unchanged copy signed with the
     * private key is accepted, so each refusal comes from its change.
     */
    public function testInRsaModeATokenChangedFromAnAcceptedOneIsRefused(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privatePem));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $publicPem = $details['key'];
        $this->restartOn(['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa', 'OAUTH_PRIVATE_KEY_PATH' => $this->file($privatePem), 'OAUTH_PUBLIC_KEY_PATH' => $this->file($publicPem)]);
        $accepted = $this->signIn($this->registeredEmail())['accessToken'];
        [$header, $claims] = self::decoded($accepted);
        $signed = static function (array $header, array $claims) use ($key): string {
            $body = self::segment($header) . '.' . self::segment($claims);
            self::assertTrue(openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256));

            return $body . '.' . SignedDpopProof::encode($signature);
        };
        $tagged = static function (array $claims) use ($publicPem): string {
            $body = self::segment(['alg' => 'HS256', 'typ' => 'at+jwt']) . '.' . self::segment($claims);

            return $body . '.' . SignedDpopProof::encode(hash_hmac('sha256', $body, $publicPem, true));
        };
        $withoutIssuer = $claims;
        unset($withoutIssuer['iss']);
        $copy = $signed($header, $claims);
        $changed = [
            $tagged($claims),
            self::segment(['alg' => 'none', 'typ' => 'at+jwt']) . '.' . self::segment($claims) . '.',
            $signed($header, $withoutIssuer),
            $signed($header, ['iss' => 'https://other.baander.app'] + $claims),
        ];

        self::assertSame(Response::HTTP_OK, $this->api('GET', '/api/auth/me', $copy)->getStatusCode());
        foreach ($changed as $token) {
            $response = $this->api('GET', '/api/auth/me', $token);
            $this->assertInvalidToken($response);
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function stagedRotations(): iterable
    {
        yield 'a new secret' => [[], 'HS256'];
        yield 'a switch to an RSA key pair' => [['--signing' => 'rsa'], 'RS256'];
    }

    /**
     * An operator stages a replacement with app:auth:rotate-secrets and restarts on the
     * configuration the bundle names. Without an offline invalidation, the access tokens in
     * use end and the session continues by refreshing.
     *
     * @param array<string, string> $options
     */
    #[DataProvider('stagedRotations')]
    public function testAfterAStagedRotationAnOldTokenIsRefusedAndTheSessionContinuesByRefreshing(array $options, string $algorithm): void
    {
        $email = $this->registeredEmail();
        $before = $this->signIn($email);
        $parent = sys_get_temp_dir() . '/baander-rotation-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($parent, 0700));
        $this->directories[] = $parent;
        self::assertNotNull(static::$kernel);
        $rotation = new CommandTester(new Application(static::$kernel)->find('app:auth:rotate-secrets'));

        self::assertSame(Command::SUCCESS, $rotation->execute(['action' => 'prepare', '--directory' => $parent . '/bundle', ...$options]), $rotation->getDisplay());
        $this->restartOn(self::configurationIn($parent . '/bundle/oauth.env'));

        $this->assertInvalidToken($this->api('GET', '/api/auth/me', $before['accessToken']));
        $after = $this->refresh($before['refreshToken']);
        self::assertSame($algorithm, self::header($after['accessToken'])['alg'] ?? null);
        self::assertSame($email, $this->profile($after['accessToken'])['email'] ?? null);
    }

    /**
     * Every other test in the suite signs in under the mode the environment selects, which the
     * container runner sets from BAANDER_TEST_ACCESS_TOKEN_SIGNING.
     */
    public function testASignInIssuesATokenOfTheModeTheEnvironmentSelects(): void
    {
        $ambient = $this->ambient['OAUTH_ACCESS_TOKEN_SIGNING']['process'];
        $this->restartOn(['OAUTH_ACCESS_TOKEN_SIGNING' => $ambient === false ? null : $ambient]);

        $tokens = $this->signIn($this->registeredEmail());

        self::assertSame($ambient === 'rsa' ? 'RS256' : 'HS256', self::header($tokens['accessToken'])['alg'] ?? null);
    }

    /**
     * Only the web server holds the secret. A console process, which issues and verifies no
     * access token, runs without the file; the web server's start check names it.
     */
    public function testWithoutTheSecretFileAConsoleCommandRunsAndTheWebServerDoesNotStart(): void
    {
        $missing = sys_get_temp_dir() . '/baander-no-secret-' . bin2hex(random_bytes(8));
        $this->restartOn(['OAUTH_ACCESS_TOKEN_SECRET_PATH' => $missing]);
        self::assertNotNull(static::$kernel);

        $command = new CommandTester(new Application(static::$kernel)->find('app:oauth:client:list'));
        self::assertSame(Command::SUCCESS, $command->execute([]), $command->getDisplay());

        $check = static::getContainer()->get(AccessTokenSigningKeyStartupCheck::class);
        self::assertInstanceOf(AccessTokenSigningKeyStartupCheck::class, $check);
        try {
            $check->boot();
            self::fail('The web server must not start without the access token secret.');
        } catch (RuntimeException $refusal) {
            self::assertStringContainsString($missing, $refusal->getMessage());
        }
    }

    /** The test environment starts on the secret the repository commits for it. */
    public function testTheWebServerStartsOnTheCommittedTestSecret(): void
    {
        $this->restartOn(['OAUTH_ACCESS_TOKEN_SIGNING' => 'hmac', 'OAUTH_ACCESS_TOKEN_SECRET_PATH' => null]);
        $path = static::getContainer()->getParameter('auth.access_token.secret_path');
        self::assertIsString($path);
        $secret = (string) file_get_contents($path) |> trim(...);
        self::assertTrue(Secrets::committed($secret), 'The test environment reads the committed test secret.');
        $check = static::getContainer()->get(AccessTokenSigningKeyStartupCheck::class);
        self::assertInstanceOf(AccessTokenSigningKeyStartupCheck::class, $check);

        $check->boot();

        $this->addToAssertionCount(1);
    }

    /**
     * Boots a fresh kernel on these settings, as a restarted instance does; a null removes one.
     *
     * @param array<string, ?string> $settings
     */
    private function restartOn(array $settings): void
    {
        $this->entityManager->close();
        static::ensureKernelShutdown();
        foreach ($settings as $name => $value) {
            self::set($name, $value);
        }
        parent::setUp();
    }

    private static function set(string $name, ?string $value): void
    {
        unset($_SERVER[$name], $_ENV[$name]);
        if ($value === null) {
            putenv($name);

            return;
        }
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }

    /** @return array{OAUTH_PRIVATE_KEY_PATH: string, OAUTH_PUBLIC_KEY_PATH: string} */
    private function rsaKeyPair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return ['OAUTH_PRIVATE_KEY_PATH' => $this->file($private), 'OAUTH_PUBLIC_KEY_PATH' => $this->file($details['key'])];
    }

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-signing-');
        self::assertNotFalse($path);
        chmod($path, 0600);
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }

    private function registeredEmail(): string
    {
        FirstPartyOAuthClient::entity(static::getContainer(), $this->entityManager);

        return $this->createTestUser(password: self::PASSWORD)->getEmail();
    }

    /** @return array{accessToken: string, refreshToken: string} */
    private function signIn(string $email): array
    {
        $this->trackLimiter('auth_login_ip', self::IP);
        $this->trackLimiter('auth_login_ip_email', self::IP . '|' . $email);
        $uri = self::ORIGIN . '/api/auth/login';
        $body = json_encode(['email' => $email, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR);
        $challenge = $this->send('POST', '/api/auth/login', ['HTTP_DPOP' => $this->key->create('POST', $uri, 'no-access-token')], $body);
        $nonce = $challenge->headers->get('DPoP-Nonce');
        self::assertIsString($nonce, (string) $challenge->getContent());

        return self::tokens($this->send('POST', '/api/auth/login', ['HTTP_DPOP' => $this->key->createWithNonce('POST', $uri, $nonce)], $body));
    }

    /** @return array{accessToken: string, refreshToken: string} */
    private function refresh(string $refreshToken): array
    {
        $uri = self::ORIGIN . '/api/auth/refresh';
        $body = json_encode(['refreshToken' => $refreshToken], JSON_THROW_ON_ERROR);
        $challenge = $this->send('POST', '/api/auth/refresh', ['HTTP_DPOP' => $this->key->create('POST', $uri, 'no-access-token')], $body);
        $nonce = $challenge->headers->get('DPoP-Nonce');
        self::assertIsString($nonce, (string) $challenge->getContent());

        return self::tokens($this->send('POST', '/api/auth/refresh', ['HTTP_DPOP' => $this->key->createWithNonce('POST', $uri, $nonce)], $body));
    }

    /** @return array<string, mixed> The profile the token's user reads */
    private function profile(string $accessToken): array
    {
        $response = $this->api('GET', '/api/auth/me', $accessToken);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $profile = self::json($response)['data'] ?? null;
        self::assertIsArray($profile);

        return $profile;
    }

    /**
     * A request under the DPoP scheme with a proof of the key that signed in.
     *
     * @param array<string, mixed>|null $content
     */
    private function api(string $method, string $path, string $accessToken, ?array $content = null): Response
    {
        return $this->send($method, $path, [
            'HTTP_AUTHORIZATION' => 'DPoP ' . $accessToken,
            'HTTP_DPOP' => $this->key->create($method, self::ORIGIN . $path, $accessToken),
        ], $content === null ? null : json_encode($content, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, string> $server */
    private function send(string $method, string $path, array $server = [], ?string $body = null): Response
    {
        $this->client->request($method, self::ORIGIN . $path, [], [], ['REMOTE_ADDR' => self::IP, 'CONTENT_TYPE' => 'application/json', ...$server], $body);

        return $this->client->getResponse();
    }

    private function assertInvalidToken(Response $response): void
    {
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('AUTH_INVALID_TOKEN', self::json($response)['error']['code'] ?? null);
    }

    /** @return array{accessToken: string, refreshToken: string} */
    private static function tokens(Response $response): array
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $data = self::json($response)['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsString($data['accessToken'] ?? null);
        self::assertIsString($data['refreshToken'] ?? null);

        return ['accessToken' => $data['accessToken'], 'refreshToken' => $data['refreshToken']];
    }

    /**
     * The settings an oauth.env file names, one KEY=VALUE per line.
     *
     * @return array<string, string>
     */
    private static function configurationIn(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        $settings = [];
        foreach ($lines as $line) {
            [$name, $value] = explode('=', $line, 2);
            $settings[$name] = $value;
        }
        $names = array_keys($settings);
        self::assertSame([], array_diff($names, self::SETTINGS), 'The bundle names only signing settings.');

        return $settings;
    }

    /** @return array{array<string, mixed>, array<string, mixed>} The header and claims of a JWT */
    private static function decoded(string $jwt): array
    {
        $segments = array_slice(explode('.', $jwt), 0, 2);

        return array_map(
            static fn (string $segment): array => json_decode((string) base64_decode(strtr($segment, '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR),
            $segments,
        );
    }

    /** @param array<string, mixed> $members */
    private static function segment(array $members): string
    {
        return SignedDpopProof::encode(json_encode($members, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed> The JOSE header of a JWT, its members in alphabetical order */
    private static function header(string $jwt): array
    {
        $header = json_decode((string) base64_decode(strtr(explode('.', $jwt)[0], '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($header);
        ksort($header);

        return $header;
    }

    /** @return array<string, mixed> */
    private static function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
