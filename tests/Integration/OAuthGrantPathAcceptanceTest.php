<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Domain\Model\User;
use App\Auth\Domain\Event\PasswordChanged;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Auth\Infrastructure\Repository\PasswordResetTokenRepository;
use App\Auth\Interface\Console\SetupClientsCommand;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Event\Outbox\OutboxRepository;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\Auth\GrantPathOAuthKernel;
use App\Tests\Fixtures\Auth\IssuanceFaults;
use App\Tests\Fixtures\Auth\RecordingLiveConnections;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Auth\WebAuthnTestCredential;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token-minting entry points through the production firewall, with real PostgreSQL and Redis.
 *
 * Password login, passkey login and refresh mint first-party tokens; the authorization
 * code grant from a pushed request with PKCE, and the device grant, mint tokens for other clients under the same
 * DPoP and fingerprint binding. Each access token stores the grant that started its chain. Passkey login signs a real WebAuthn assertion with an
 * ES256 test authenticator.
 */
final class OAuthGrantPathAcceptanceTest extends TestCase
{
    private const string ORIGIN = 'https://baander.app';
    private const string PASSWORD = 'grant-path-test-password';
    private const string REDIRECT = 'https://baander.app/callback';

    private static string $sharedDirectory;
    private GrantPathOAuthKernel $kernel;
    private EntityManagerInterface $manager;
    private Connection $connection;
    private User $user;
    private string $ip;
    /** @var list<string> Public IDs of clients a test registered */
    private array $clients = [];

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$sharedDirectory)) {
            new Filesystem()->remove(self::$sharedDirectory);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        if (!isset(self::$sharedDirectory)) {
            self::$sharedDirectory = sys_get_temp_dir() . '/baander-oauth-grant-paths-' . (random_bytes(8) |> bin2hex(...));
            self::assertTrue(mkdir(self::$sharedDirectory, 0700));
            AccessTokenTestKey::create(self::$sharedDirectory);
        }
        $this->kernel = new GrantPathOAuthKernel(self::$sharedDirectory, $url);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        self::assertSame('prod', $container->getParameter('kernel.environment'));
        $manager = $container->get('oauth.acceptance.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $this->manager = $manager;
        $this->connection = $manager->getConnection();
        // Login rate limits are per client IP; isolate each test's budget.
        $this->ip = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));

        $users = $container->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $this->user = User::register(
            new Email('grant-path-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app'),
            password_hash(self::PASSWORD, PASSWORD_BCRYPT),
            'Grant path user',
        );
        $this->user->verifyEmail();
        $users->save($this->user);

        // Login and passkey login always issue to the configured first-party SPA client.
        // The row is the same one `app:auth:setup-clients` seeds and is left in place.
        $spaClientId = $container->getParameter('auth.spa_client_id');
        self::assertIsString($spaClientId);
        if ($this->connection->fetchOne('SELECT 1 FROM oauth_clients WHERE public_id = ?', [$spaClientId]) === false) {
            $this->manager->persist(new ClientEntity(
                PublicId::fromString($spaClientId),
                'Grant path SPA',
                json_encode([self::REDIRECT], JSON_THROW_ON_ERROR),
                passwordClient: true,
                firstParty: true,
            ));
        }
        $this->manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection, $this->user)) {
            // Access tokens, with their refresh tokens and token metadata, authorization and
            // device codes, and passkeys cascade from the user; codes also cascade from their client.
            $this->removeUserFixture($this->user);
            foreach ($this->clients as $publicId) {
                $this->connection->executeStatement('DELETE FROM oauth_clients WHERE public_id = ?', [$publicId]);
            }
        }
        if (isset($this->manager) && $this->manager->isOpen()) {
            $this->manager->close();
        }
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        parent::tearDown();
    }

    private function removeUserFixture(User $user): void
    {
        $userId = $user->getId()->toString();
        // These production-kernel writes commit independently of DAMA. Durable events
        // have no user foreign key and must leave with the account that produced them.
        $this->connection->executeStatement(
            "DELETE FROM domain_event_outbox WHERE payload->>'user_id' = :userId",
            ['userId' => $userId],
        );
        $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
    }

    public function testCleanupRemovesItsCommittedEventsAndPreservesAnotherUsersEvent(): void
    {
        $suffix = random_bytes(8) |> bin2hex(...);
        $other = User::register(
            new Email('grant-path-cleanup-' . $suffix . '@baander.app'),
            password_hash(self::PASSWORD, PASSWORD_BCRYPT),
            'Unrelated grant path user',
        );
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $users->save($other);

        try {
            $event = new PasswordChanged($other->getId(), new Email($other->getEmail()));
            new OutboxRepository($this->connection)->append($event::class, $event->eventName(), $event->toPayload());
            $otherEvent = $this->connection->fetchOne(
                "SELECT id FROM domain_event_outbox WHERE payload->>'user_id' = :userId",
                ['userId' => $other->getId()->toString()],
            );
            self::assertNotFalse($otherEvent);

            $web = new SignedDpopProof();
            $login = $this->login($web);
            $response = $this->asUser($login['accessToken'], $web, 'PUT', '/api/auth/me/password', json: [
                'currentPassword' => self::PASSWORD,
                'newPassword' => 'grant-path-cleanup-new-password',
            ]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('user.password_changed', $this->connection->fetchOne(
                "SELECT event_name FROM domain_event_outbox WHERE payload->>'user_id' = :userId",
                ['userId' => $this->user->getId()->toString()],
            ));

            $this->removeUserFixture($this->user);

            self::assertFalse($this->connection->fetchOne('SELECT id FROM users WHERE id = ?', [$this->user->getId()->toString()]));
            self::assertFalse($this->connection->fetchOne(
                "SELECT id FROM domain_event_outbox WHERE payload->>'user_id' = :userId",
                ['userId' => $this->user->getId()->toString()],
            ));
            self::assertSame($otherEvent, $this->connection->fetchOne('SELECT id FROM domain_event_outbox WHERE id = ?', [$otherEvent]));
            self::assertSame($other->getId()->toString(), $this->connection->fetchOne('SELECT id FROM users WHERE id = ?', [$other->getId()->toString()]));
        } finally {
            $this->removeUserFixture($other);
        }
    }

    public function testPasswordLoginPersistsTheProofKeyBindingOfTheIssuedAccessToken(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);

        $claims = self::claims($login['accessToken']);
        self::assertSame(['jkt' => $key->thumbprint()], $claims['cnf'] ?? null);
        self::assertSame($key->thumbprint(), $this->storedBinding($claims['jti']));
    }

    public function testPasswordLoginUpgradesTheHashAndPreservesSessionsAndResetLinks(): void
    {
        $existingKey = new SignedDpopProof();
        $existing = $this->login($existingKey);
        $oldHash = password_hash(self::PASSWORD, PASSWORD_BCRYPT);
        $this->connection->executeStatement(
            'UPDATE users SET password = ? WHERE id = ?',
            [$oldHash, $this->user->getId()->toString()],
        );
        $this->manager->clear();
        $epoch = $this->connection->fetchOne('SELECT credential_epoch FROM users WHERE id = ?', [$this->user->getId()->toString()]);
        $resetToken = random_bytes(32) |> bin2hex(...);
        new PasswordResetTokenRepository($this->connection)->issue(
            $this->user->getId(),
            $resetToken,
            new DateTimeImmutable('+1 hour'),
        );

        $this->login(new SignedDpopProof());

        $upgradedHash = $this->storedPassword();
        self::assertNotSame($oldHash, $upgradedHash);
        self::assertSame('argon2id', password_get_info($upgradedHash)['algoName']);
        self::assertTrue(password_verify(self::PASSWORD, $upgradedHash));
        self::assertSame($epoch, $this->connection->fetchOne(
            'SELECT credential_epoch FROM users WHERE id = ?',
            [$this->user->getId()->toString()],
        ));
        self::assertSame(200, $this->me($existing['accessToken'], $existingKey)->getStatusCode());
        $refresh = $this->refresh($existing['refreshToken'], $existingKey, $existing['nonce']);
        self::assertSame(200, $refresh->getStatusCode(), (string) $refresh->getContent());
        $reset = $this->send('POST', '/api/auth/password/reset', json: [
            'token' => $resetToken,
            'password' => 'password-after-rehash-reset',
        ]);
        self::assertSame(200, $reset->getStatusCode(), (string) $reset->getContent());
    }

    public function testPasswordLoginKeepsACurrentHash(): void
    {
        $this->login(new SignedDpopProof());
        $currentHash = $this->storedPassword();

        $this->login(new SignedDpopProof());

        self::assertSame($currentHash, $this->storedPassword());
    }

    public function testAWrongPasswordLeavesAnObsoleteHashUntouched(): void
    {
        $oldHash = $this->storedPassword();
        $key = new SignedDpopProof();

        $response = $this->send('POST', '/api/auth/login', json: [
            'email' => $this->user->getEmail(),
            'password' => 'incorrect-password',
        ], headers: [
            'DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login', $this->nonce()),
        ]);

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($oldHash, $this->storedPassword());
    }

    public function testASigningFailureRollsBackThePasswordHashUpgrade(): void
    {
        $oldHash = $this->storedPassword();
        $key = new SignedDpopProof();
        $nonce = $this->nonce();
        $faultDirectory = self::$sharedDirectory . '/rehash-signing-fault-' . (random_bytes(8) |> bin2hex(...));
        self::assertTrue(mkdir($faultDirectory, 0700));
        self::assertTrue(touch(IssuanceFaults::path($faultDirectory, IssuanceFaults::SIGN_FAIL_ONCE)));
        $previousFaultDirectory = getenv(IssuanceFaults::ENVIRONMENT_VARIABLE);
        putenv(IssuanceFaults::ENVIRONMENT_VARIABLE . '=' . $faultDirectory);

        try {
            $response = $this->send('POST', '/api/auth/login', json: [
                'email' => $this->user->getEmail(),
                'password' => self::PASSWORD,
            ], headers: [
                'DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login', $nonce),
            ]);

            self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
            self::assertFalse(IssuanceFaults::isSet($faultDirectory, IssuanceFaults::SIGN_FAIL_ONCE));
            self::assertSame($oldHash, $this->storedPassword());
            self::assertSame(0, (int) $this->connection->fetchOne(
                'SELECT count(*) FROM oauth_access_tokens WHERE user_id = ?',
                [$this->user->getId()->toString()],
            ));
        } finally {
            putenv($previousFaultDirectory === false
                ? IssuanceFaults::ENVIRONMENT_VARIABLE
                : IssuanceFaults::ENVIRONMENT_VARIABLE . '=' . $previousFaultDirectory);
            new Filesystem()->remove($faultDirectory);
        }
    }

    public function testRefreshRejectsAProofSignedByAnotherKey(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);

        $stolen = $this->refresh($login['refreshToken'], new SignedDpopProof(), $login['nonce']);
        self::assertSame(401, $stolen->getStatusCode(), (string) $stolen->getContent());

        // The rejected attempt neither consumed the token nor revoked its chain.
        $owner = $this->refresh($login['refreshToken'], $key, $this->nonce());
        self::assertSame(200, $owner->getStatusCode(), (string) $owner->getContent());
    }

    /** Reuse of a rotated token, graced or replayed, is the matrix of RefreshTokenGraceTest. */
    public function testRefreshRotatesWithinTheBinding(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);

        $rotated = $this->refresh($login['refreshToken'], $key, $login['nonce']);
        self::assertSame(200, $rotated->getStatusCode(), (string) $rotated->getContent());
        $data = json_decode((string) $rotated->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertNotSame($login['refreshToken'], $data['refreshToken']);
        $claims = self::claims($data['accessToken']);
        self::assertSame(['jkt' => $key->thumbprint()], $claims['cnf'] ?? null);
        self::assertSame($key->thumbprint(), $this->storedBinding($claims['jti']));
        self::assertSame(200, $this->me($data['accessToken'], $key)->getStatusCode());
    }

    /**
     * Every rotation copies the sign-in grant of the chain's first pair, so a password session
     * stays first-party: the rotated token still manages the user's own clients.
     */
    public function testRotationKeepsThePasswordSignInOfTheChainAndItsFirstPartyAuthority(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);
        $accessTokens = [$login['accessToken']];
        $refreshToken = $login['refreshToken'];

        for ($rotation = 0; $rotation < 2; ++$rotation) {
            $response = $this->refresh($refreshToken, $key, $this->nonce());
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
            $accessTokens[] = $data['accessToken'];
            $refreshToken = $data['refreshToken'];
        }

        self::assertSame(
            ['password', 'password', 'password'],
            array_map(fn (string $jwt): string => $this->storedGrant(self::claims($jwt)['jti']), $accessTokens),
        );
        $clients = $this->asUser(array_last($accessTokens), $key, 'GET', '/api/oauth/clients/');
        self::assertSame(200, $clients->getStatusCode(), (string) $clients->getContent());
    }

    public function testRefreshRejectsARevokedRefreshToken(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);
        self::assertSame(1, $this->connection->executeStatement(
            'UPDATE oauth_refresh_tokens SET revoked = TRUE WHERE token_id = ?',
            [hash('sha256', $login['refreshToken'])],
        ));

        $response = $this->refresh($login['refreshToken'], $key, $login['nonce']);
        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function refusedRefreshes(): iterable
    {
        yield 'unknown token' => ['unknown'];
        yield 'malformed token' => ['malformed'];
        yield 'expired token' => ['expired'];
        yield 'disabled account' => ['disabled'];
        yield 'revoked client' => ['client revoked'];
    }

    /** A refused grant answers 401, and the web client signs out. */
    #[DataProvider('refusedRefreshes')]
    public function testRefreshRefusesAnInvalidGrantWith401(string $kind): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);
        $spaClientId = $this->kernel->getContainer()->getParameter('auth.spa_client_id');
        $refreshToken = $login['refreshToken'];
        switch ($kind) {
            case 'unknown':
                $refreshToken = str_repeat('u', 80);
                break;
            case 'malformed':
                $refreshToken = 'short-token';
                break;
            case 'expired':
                $this->connection->executeStatement(
                    "UPDATE oauth_refresh_tokens SET expires_at = now() - interval '1 hour' WHERE token_id = ?",
                    [hash('sha256', $refreshToken)],
                );
                break;
            case 'disabled':
                // Disabling through the use case also revokes the tokens; this leaves the
                // pair that a refresh racing the disable rotated past that revocation.
                $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
                self::assertInstanceOf(UserRepositoryInterface::class, $users);
                $this->user->disable();
                $users->save($this->user);
                break;
            case 'client revoked':
                $this->connection->executeStatement('UPDATE oauth_clients SET revoked = TRUE WHERE public_id = ?', [$spaClientId]);
                break;
        }

        try {
            $response = $this->refresh($refreshToken, $key, $login['nonce']);
        } finally {
            // The first-party client row is shared by every test.
            $this->connection->executeStatement('UPDATE oauth_clients SET revoked = FALSE WHERE public_id = ?', [$spaClientId]);
        }

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull($response->headers->get('Retry-After'));
        $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'];
        self::assertSame(['message' => 'Invalid or expired token.', 'code' => 401], $error);
    }

    /**
     * A server fault, here a database that is restarting, is not a verdict on the token:
     * 503 with Retry-After keeps the client signed in, and the token still rotates once
     * the database is back.
     */
    public function testRefreshAnswers503WhileTheDatabaseIsRestarting(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);

        // While PostgreSQL restarts it ends every session and refuses new ones.
        $database = $this->connection->getDatabase();
        self::assertIsString($database);
        $admin = DriverManager::getConnection(['dbname' => 'postgres'] + $this->connection->getParams());
        try {
            $admin->executeStatement(sprintf('ALTER DATABASE %s WITH ALLOW_CONNECTIONS false', $admin->quoteSingleIdentifier($database)));
            $admin->executeQuery(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND backend_type = 'client backend' AND usename = CURRENT_USER",
                [$database],
            );

            $response = $this->refresh($login['refreshToken'], $key, $login['nonce']);
        } finally {
            $admin->executeStatement(sprintf('ALTER DATABASE %s WITH ALLOW_CONNECTIONS true', $admin->quoteSingleIdentifier($database)));
            $admin->close();
            $this->connection->close();
        }

        self::assertSame(503, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('5', $response->headers->get('Retry-After'));
        $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'];
        self::assertSame(['message' => 'Internal server error.', 'code' => 503], $error);
        self::assertStringNotContainsStringIgnoringCase('SQLSTATE', (string) $response->getContent());
        self::assertStringNotContainsStringIgnoringCase('terminat', (string) $response->getContent());

        $retry = $this->refresh($login['refreshToken'], $key, $this->nonce());
        self::assertSame(200, $retry->getStatusCode(), (string) $retry->getContent());
    }

    public function testPasskeyLoginIssuesProofBoundTokensUsableOnTheApiAndRefreshableWithTheSameKey(): void
    {
        $key = new SignedDpopProof();
        $credential = $this->registerPasskey();
        $assertion = $this->passkeyAssertion($credential);

        // The proof is checked before the ceremony, so the nonce challenge leaves the assertion redeemable.
        $challenge = $this->passkeyLogin($assertion, $key->create('POST', self::ORIGIN . '/api/auth/login/passkey', 'no-access-token'));
        self::assertSame(400, $challenge->getStatusCode(), (string) $challenge->getContent());
        self::assertSame('use_dpop_nonce', json_decode((string) $challenge->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']);
        $nonce = $challenge->headers->get('DPoP-Nonce');
        self::assertIsString($nonce);

        $response = $this->passkeyLogin($assertion, $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login/passkey', $nonce));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame($this->user->getEmail(), $data['user']['email']);
        $claims = self::claims($data['accessToken']);
        self::assertSame(['jkt' => $key->thumbprint()], $claims['cnf'] ?? null);
        self::assertSame($key->thumbprint(), $this->storedBinding($claims['jti']));
        self::assertSame('passkey', $this->storedGrant($claims['jti']));

        $me = $this->me($data['accessToken'], $key);
        self::assertSame(200, $me->getStatusCode(), (string) $me->getContent());
        self::assertSame($this->user->getEmail(), json_decode((string) $me->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['email']);

        $loginNonce = $response->headers->get('DPoP-Nonce');
        self::assertIsString($loginNonce);
        $refresh = $this->refresh($data['refreshToken'], $key, $loginNonce);
        self::assertSame(200, $refresh->getStatusCode(), (string) $refresh->getContent());
        $rotated = json_decode((string) $refresh->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame(200, $this->me($rotated['accessToken'], $key)->getStatusCode());
        self::assertSame('passkey', $this->storedGrant(self::claims($rotated['accessToken'])['jti']));
    }

    /** @return iterable<string, array{string}> */
    public static function rejectedPasskeyProofs(): iterable
    {
        yield 'missing proof' => ['missing'];
        yield 'proof without nonce' => ['nonce-less'];
        yield 'unissued nonce' => ['unissued-nonce'];
        yield 'proof for another endpoint' => ['wrong-uri'];
    }

    #[DataProvider('rejectedPasskeyProofs')]
    public function testPasskeyLoginRejectsAMissingOrInvalidProofWithoutIssuingTokens(string $kind): void
    {
        $key = new SignedDpopProof();
        $assertion = $this->passkeyAssertion($this->registerPasskey());
        $uri = self::ORIGIN . '/api/auth/login/passkey';
        $proof = match ($kind) {
            'missing' => null,
            'nonce-less' => $key->create('POST', $uri, 'no-access-token'),
            'unissued-nonce' => $key->createWithNonce('POST', $uri, random_bytes(32) |> bin2hex(...)),
            default => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login', $this->nonce()),
        };

        $response = $this->passkeyLogin($assertion, $proof);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertArrayNotHasKey('data', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM oauth_access_tokens WHERE user_id = ?', [$this->user->getId()->toString()]));
    }

    public function testPasskeyRefreshRejectsAProofSignedByAnotherKey(): void
    {
        $key = new SignedDpopProof();
        $assertion = $this->passkeyAssertion($this->registerPasskey());
        $response = $this->passkeyLogin($assertion, $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login/passkey', $this->nonce()));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];

        $stolen = $this->refresh($data['refreshToken'], new SignedDpopProof(), $this->nonce());
        self::assertSame(401, $stolen->getStatusCode(), (string) $stolen->getContent());

        $owner = $this->refresh($data['refreshToken'], $key, $this->nonce());
        self::assertSame(200, $owner->getStatusCode(), (string) $owner->getContent());
    }

    /** An existing session cannot stand in for the passkey ceremony. */
    public function testPasskeyLoginRequiresAVerifiedAssertionEvenWithAnAccessToken(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);
        $uri = self::ORIGIN . '/api/auth/login/passkey';

        $response = $this->send('POST', '/api/auth/login/passkey', json: [
            'challengeKey' => 'grant-path-challenge',
            'response' => ['id' => 'grant-path-credential'],
        ], headers: [
            'Authorization' => 'DPoP ' . $login['accessToken'],
            'DPoP' => $key->createWithNonce('POST', $uri, $login['nonce'], $login['accessToken']),
        ]);

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM oauth_access_tokens WHERE user_id = ?', [$this->user->getId()->toString()]));
    }

    public function testFingerprintBoundTokenAuthenticatesOnlyWithTheMatchingFingerprint(): void
    {
        $key = new SignedDpopProof();
        $fingerprint = hash('sha256', 'grant-path-device');
        $login = $this->login($key, $fingerprint);

        self::assertSame(200, $this->me($login['accessToken'], $key, $fingerprint)->getStatusCode());
        self::assertSame(401, $this->me($login['accessToken'], $key, hash('sha256', 'other-device'))->getStatusCode());
        self::assertSame(401, $this->me($login['accessToken'], $key)->getStatusCode());

        // Rotation keeps the binding.
        $refresh = $this->refresh($login['refreshToken'], $key, $login['nonce']);
        self::assertSame(200, $refresh->getStatusCode(), (string) $refresh->getContent());
        $rotated = json_decode((string) $refresh->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['accessToken'];
        self::assertSame(200, $this->me($rotated, $key, $fingerprint)->getStatusCode());
        self::assertSame(401, $this->me($rotated, $key, hash('sha256', 'other-device'))->getStatusCode());
    }

    /** First-party clients do not send a fingerprint today; their tokens stay usable. */
    public function testTokenIssuedWithoutAFingerprintIgnoresTheFingerprintHeader(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);

        self::assertSame(200, $this->me($login['accessToken'], $key)->getStatusCode());
        self::assertSame(200, $this->me($login['accessToken'], $key, hash('sha256', 'any-device'))->getStatusCode());
    }

    /** Introspection stays removed: it always answered inactive. */
    public function testIntrospectionIsNotRouted(): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);
        $path = '/api/oauth/introspect';

        $authenticated = $this->send('POST', $path, headers: [
            'Authorization' => 'DPoP ' . $login['accessToken'],
            'DPoP' => $key->create('POST', self::ORIGIN . $path, $login['accessToken']),
        ]);
        self::assertSame(404, $authenticated->getStatusCode(), (string) $authenticated->getContent());
    }

    public function testAuthorizationServerMetadataAdvertisesTheGrants(): void
    {
        $response = $this->send('GET', '/.well-known/oauth-authorization-server');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $metadata = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('https://baander.app', $metadata['issuer']);
        self::assertSame('https://baander.app/api/oauth/token', $metadata['token_endpoint']);
        self::assertSame('https://baander.app/oauth/authorize', $metadata['authorization_endpoint'], 'The web app consent page.');
        self::assertSame('https://baander.app/api/oauth/device/authorize', $metadata['device_authorization_endpoint']);
        self::assertSame('https://baander.app/api/oauth/par', $metadata['pushed_authorization_request_endpoint']);
        self::assertTrue($metadata['require_pushed_authorization_requests']);
        self::assertSame(['S256'], $metadata['code_challenge_methods_supported']);
        self::assertContains('urn:ietf:params:oauth:grant-type:device_code', $metadata['grant_types_supported']);
        self::assertSame(['profile', 'email', 'library', 'playlist', 'preferences', 'live'], $metadata['scopes_supported']);
    }

    /**
     * RFC 9068: an access token names its issuer and type. A token signed with the RSA key pair
     * names the key the JWKS publishes; in the default HMAC mode the JWKS publishes no key.
     */
    public function testAnAccessTokenNamesItsIssuerTypeAndTheKeyTheJwksPublishes(): void
    {
        $login = $this->login(new SignedDpopProof());
        [$encodedHeader] = explode('.', $login['accessToken']);
        $header = json_decode((string) base64_decode(strtr($encodedHeader, '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);

        $jwks = $this->send('GET', '/.well-known/jwks.json');
        self::assertSame(200, $jwks->getStatusCode(), (string) $jwks->getContent());
        $keys = json_decode((string) $jwks->getContent(), true, flags: JSON_THROW_ON_ERROR)['keys'];

        self::assertSame('at+jwt', $header['typ']);
        if ($this->kernel->getContainer()->getParameter('auth.access_token.signing') === 'rsa') {
            self::assertSame([$header['kid']], array_column($keys, 'kid'));
        } else {
            self::assertSame(['HS256', []], [$header['alg'], $keys]);
            self::assertArrayNotHasKey('kid', $header);
        }
        self::assertSame('https://baander.app', self::claims($login['accessToken'])['iss']);
    }

    public function testTokenEndpointRequiresANonceBearingProof(): void
    {
        $device = $this->deviceClient();

        $missing = $this->send('POST', '/api/oauth/token', form: ['grant_type' => 'refresh_token', 'client_id' => $device, 'refresh_token' => str_repeat('r', 80)]);
        self::assertSame(400, $missing->getStatusCode(), (string) $missing->getContent());
        $error = json_decode((string) $missing->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('invalid_dpop_proof', $error['error'], 'RFC 9449: an OAuth error, not the API error envelope.');
        self::assertIsString($error['error_description']);
        self::assertIsString($missing->headers->get('DPoP-Nonce'));
        self::assertStringContainsString('no-store', (string) $missing->headers->get('Cache-Control'));

        $wrongEndpoint = $this->send('POST', '/api/oauth/token', form: ['grant_type' => 'refresh_token', 'client_id' => $device, 'refresh_token' => str_repeat('r', 80)], headers: [
            'DPoP' => new SignedDpopProof()->createWithNonce('POST', self::ORIGIN . '/api/auth/refresh', $this->nonce()),
        ]);
        self::assertSame(400, $wrongEndpoint->getStatusCode());
        self::assertSame('invalid_dpop_proof', json_decode((string) $wrongEndpoint->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']);
        self::assertIsString($wrongEndpoint->headers->get('DPoP-Nonce'));

        $noNonce = $this->send('POST', '/api/oauth/token', form: ['grant_type' => 'refresh_token', 'client_id' => $device, 'refresh_token' => str_repeat('r', 80)], headers: [
            'DPoP' => new SignedDpopProof()->create('POST', self::ORIGIN . '/api/oauth/token', 'none'),
        ]);
        self::assertSame(400, $noNonce->getStatusCode());
        self::assertSame('use_dpop_nonce', json_decode((string) $noNonce->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']);
        self::assertIsString($noNonce->headers->get('DPoP-Nonce'));
    }

    /**
     * RFC 8628 end to end: the TV asks for codes, polls while the user decides, the
     * signed-in user approves on the web, and the TV receives a pair bound to its key.
     */
    public function testDeviceFlowIssuesProofBoundTokensToTheApprovingUser(): void
    {
        $tv = new SignedDpopProof();
        $clientId = $this->deviceClient();
        $tvFingerprint = hash('sha256', 'living-room-tv');

        // RFC 8628 section 3.1: form-encoded client_id and scope.
        $authorization = $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $clientId, 'scope' => 'library playlist admin']);
        self::assertSame(200, $authorization->getStatusCode(), (string) $authorization->getContent());
        self::assertStringContainsString('no-store', (string) $authorization->headers->get('Cache-Control'));
        $codes = json_decode((string) $authorization->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['device_code', 'user_code', 'verification_uri', 'verification_uri_complete', 'expires_in', 'interval'], array_keys($codes));
        self::assertSame('https://baander.app/device', $codes['verification_uri']);
        self::assertSame('https://baander.app/device?user_code=' . rawurlencode($codes['user_code']), $codes['verification_uri_complete']);
        self::assertSame(900, $codes['expires_in']);
        self::assertSame(5, $codes['interval']);

        // The user has not decided: pending, then slow_down for polling too soon.
        [$pending, $nonce] = $this->pollDevice($tv, $clientId, $codes['device_code'], $this->nonce(), $tvFingerprint);
        self::assertSame(['authorization_pending', 400], [$pending['error'], $pending['status']]);
        [$slowDown, $nonce] = $this->pollDevice($tv, $clientId, $codes['device_code'], $nonce, $tvFingerprint);
        self::assertSame(['slow_down', 400], [$slowDown['error'], $slowDown['status']]);

        // The signed-in user looks the code up as typed and approves it.
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $typed = str_replace('-', ' ', $codes['user_code']) |> strtolower(...);
        $lookup = $this->asUser($login['accessToken'], $web, 'GET', '/api/oauth/device/verify', query: ['user_code' => $typed]);
        self::assertSame(200, $lookup->getStatusCode(), (string) $lookup->getContent());
        $request = json_decode((string) $lookup->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame('Grant path TV', $request['clientName']);
        self::assertSame($clientId, $request['clientId']);
        self::assertSame($codes['user_code'], $request['userCode']);
        self::assertSame(['library', 'playlist'], $request['scopes']);
        self::assertIsString($request['expiresAt']);
        $approval = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $typed, 'decision' => 'approve']);
        self::assertSame(200, $approval->getStatusCode(), (string) $approval->getContent());
        self::assertSame('approved', json_decode((string) $approval->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['decision']);

        [$tokens, $nonce] = $this->pollDevice($tv, $clientId, $codes['device_code'], $nonce, $tvFingerprint);
        self::assertSame(200, $tokens['status'], json_encode($tokens, JSON_THROW_ON_ERROR));
        self::assertTokenResponse($tokens, 'library playlist');
        $claims = self::claims($tokens['access_token']);
        self::assertSame(['jkt' => $tv->thumbprint()], $claims['cnf']);
        self::assertSame($this->user->getPublicId()->toString(), $claims['sub']);
        self::assertSame('device_code', $this->storedGrant($claims['jti']));
        self::assertSame(200, $this->devices($tokens['access_token'], $tv, $tvFingerprint)->getStatusCode());
        self::assertSame(401, $this->devices($tokens['access_token'], $tv)->getStatusCode(), 'The TV fingerprint binding applies.');

        // The code is spent; refresh at the token endpoint needs the TV key.
        [$again, $nonce] = $this->pollDevice($tv, $clientId, $codes['device_code'], $nonce, $tvFingerprint);
        self::assertSame('invalid_grant', $again['error']);
        [$stolen, $nonce] = $this->tokenRequest(new SignedDpopProof(), $nonce, ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']]);
        self::assertSame('invalid_grant', $stolen['error']);
        [$refreshed] = $this->tokenRequest($tv, $nonce, ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']], $tvFingerprint);
        self::assertSame(200, $refreshed['status'], json_encode($refreshed, JSON_THROW_ON_ERROR));
        self::assertTokenResponse($refreshed, 'library playlist');
        self::assertSame(['jkt' => $tv->thumbprint()], self::claims($refreshed['access_token'])['cnf']);
        self::assertSame('device_code', $this->storedGrant(self::claims($refreshed['access_token'])['jti']));
        self::assertSame(200, $this->devices($refreshed['access_token'], $tv, $tvFingerprint)->getStatusCode());
    }

    /** A password change revokes the user's other tokens, including those the device grant issued. */
    public function testPasswordChangeRevokesDeviceGrantTokens(): void
    {
        $tv = new SignedDpopProof();
        $clientId = $this->deviceClient();
        $codes = json_decode((string) $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $clientId, 'scope' => 'library'])->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $approval = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'approve']);
        self::assertSame(200, $approval->getStatusCode(), (string) $approval->getContent());
        [$tokens, $nonce] = $this->pollDevice($tv, $clientId, $codes['device_code'], $this->nonce());
        self::assertSame(200, $tokens['status'], json_encode($tokens, JSON_THROW_ON_ERROR));
        self::assertSame(200, $this->devices($tokens['access_token'], $tv)->getStatusCode());

        $change = $this->asUser($login['accessToken'], $web, 'PUT', '/api/auth/me/password', json: [
            'currentPassword' => self::PASSWORD,
            'newPassword' => 'grant-path-new-password',
        ]);
        self::assertSame(200, $change->getStatusCode(), (string) $change->getContent());

        self::assertSame(401, $this->devices($tokens['access_token'], $tv)->getStatusCode());
        [$refresh] = $this->tokenRequest($tv, $nonce, ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']]);
        self::assertSame('invalid_grant', $refresh['error']);
        self::assertSame(200, $this->me($login['accessToken'], $web)->getStatusCode(), 'The session that changed the password keeps its chain.');
    }

    /**
     * A device code approved by a session that a password change then ended issues no tokens:
     * the code carries the credential epoch of the approving token.
     */
    public function testADeviceCodeApprovedBeforeAPasswordChangeIsRefusedAfterIt(): void
    {
        $tv = new SignedDpopProof();
        $clientId = $this->deviceClient();
        $codes = json_decode((string) $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $clientId, 'scope' => 'library'])->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $approval = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'approve']);
        self::assertSame(200, $approval->getStatusCode(), (string) $approval->getContent());

        $this->changePassword($login['accessToken'], $web);

        [$poll] = $this->pollDevice($tv, $clientId, $codes['device_code'], $this->nonce());
        self::assertSame(['invalid_grant', 400], [$poll['error'], $poll['status']], json_encode($poll, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->issuedTo($clientId), 'The device received no tokens.');
    }

    /** An authorization code created before a password change is refused after it. */
    public function testAnAuthorizationCodeCreatedBeforeAPasswordChangeIsRefusedAfterIt(): void
    {
        $clientId = $this->publicClient();
        [$verifier, $challenge] = self::pkcePair();
        $app = new SignedDpopProof();
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $redirect = $this->decide($login['accessToken'], $web, ['client_id' => $clientId, 'request_uri' => $this->push($clientId, $challenge, proof: $app), 'decision' => 'approve']);
        self::assertArrayHasKey('code', $redirect);

        $this->changePassword($login['accessToken'], $web);

        [$exchange] = $this->tokenRequest($app, $this->nonce(), [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $redirect['code'],
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
        ]);
        self::assertSame(['invalid_grant', 400], [$exchange['error'], $exchange['status']], json_encode($exchange, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->issuedTo($clientId), 'The client received no tokens.');
    }

    /**
     * A refresh chain ends at its absolute lifetime even while its latest token is inside
     * its own sliding lifetime; the token endpoint answers invalid_grant.
     */
    public function testAChainPastItsAbsoluteLifetimeFailsToRefreshWithinItsSlidingWindow(): void
    {
        [$tv, $clientId, $tokens, $nonce] = $this->deviceTokens();
        $hash = hash('sha256', $tokens['refresh_token']);
        $this->connection->executeStatement(
            "UPDATE oauth_refresh_tokens SET chain_expires_at = now() - interval '1 second' WHERE token_id = ?",
            [$hash],
        );
        self::assertTrue((bool) $this->connection->fetchOne('SELECT expires_at > now() FROM oauth_refresh_tokens WHERE token_id = ?', [$hash]), 'The token is inside its sliding window.');

        [$refresh] = $this->tokenRequest($tv, $nonce, ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']]);

        self::assertSame(['invalid_grant', 400], [$refresh['error'], $refresh['status']], json_encode($refresh, JSON_THROW_ON_ERROR));
    }

    /**
     * Each chain gets the configured absolute lifetime when it starts, and a rotation copies
     * it unchanged. The table holds no value equal to an issued refresh token.
     */
    public function testRefreshTokensAreStoredAsHashesAndRotationKeepsTheChainExpiry(): void
    {
        [$tv, $clientId, $tokens, $nonce] = $this->deviceTokens();
        $first = $this->connection->fetchAssociative(
            "SELECT chain_id, chain_expires_at, extract(epoch FROM chain_expires_at - created_at) AS lifetime FROM oauth_refresh_tokens WHERE token_id = ?",
            [hash('sha256', $tokens['refresh_token'])],
        );
        self::assertIsArray($first, 'The refresh token is stored under its SHA-256 hash.');
        self::assertEqualsWithDelta(7776000, (float) $first['lifetime'], 5);

        [$refreshed] = $this->tokenRequest($tv, $nonce, ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']]);
        self::assertSame(200, $refreshed['status'], json_encode($refreshed, JSON_THROW_ON_ERROR));

        self::assertSame(
            [$first['chain_expires_at']],
            $this->connection->fetchFirstColumn('SELECT DISTINCT chain_expires_at FROM oauth_refresh_tokens WHERE chain_id = ?', [$first['chain_id']]),
        );
        self::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT count(*) FROM oauth_refresh_tokens WHERE token_id IN (?, ?)',
            [$tokens['refresh_token'], $refreshed['refresh_token']],
        ), 'No stored value equals an issued refresh token.');
    }

    /**
     * The table holds only the SHA-256 hash of an issued device code, so a database reader
     * who polls with the stored value of an approved code receives no tokens.
     */
    public function testADeviceCodeIsStoredOnlyAsItsHash(): void
    {
        $clientId = $this->deviceClient();
        $codes = json_decode((string) $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $clientId, 'scope' => 'library'])->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_device_codes WHERE device_code = ?', [$codes['device_code']]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_device_codes WHERE device_code = ?', [hash('sha256', $codes['device_code'])]));

        $web = new SignedDpopProof();
        $login = $this->login($web);
        $approval = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'approve']);
        self::assertSame(200, $approval->getStatusCode(), (string) $approval->getContent());
        $stored = $this->connection->fetchOne(
            'SELECT d.device_code FROM oauth_device_codes d JOIN oauth_clients c ON c.id = d.client_id WHERE c.public_id = ?',
            [$clientId],
        );
        self::assertIsString($stored);

        [$reader, $nonce] = $this->pollDevice(new SignedDpopProof(), $clientId, $stored, $this->nonce());
        self::assertSame(['invalid_grant', 400], [$reader['error'], $reader['status']], json_encode($reader, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->issuedTo($clientId), 'The stored value redeems nothing.');
        [$tv] = $this->pollDevice(new SignedDpopProof(), $clientId, $codes['device_code'], $nonce);
        self::assertSame(200, $tv['status'], json_encode($tv, JSON_THROW_ON_ERROR));
    }

    /** A database reader holds only the SHA-256 hash of an authorization code issued on consent. */
    public function testAnAuthorizationCodeIsStoredOnlyAsItsHash(): void
    {
        $clientId = $this->publicClient();
        [, $challenge] = self::pkcePair();
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $redirect = $this->decide($login['accessToken'], $web, ['client_id' => $clientId, 'request_uri' => $this->push($clientId, $challenge, proof: new SignedDpopProof()), 'decision' => 'approve']);
        self::assertArrayHasKey('code', $redirect);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_auth_codes WHERE code_id = ?', [$redirect['code']]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_auth_codes WHERE code_id = ?', [hash('sha256', $redirect['code'])]));
    }

    public function testDeniedDeviceRequestAnswersAccessDenied(): void
    {
        $tv = new SignedDpopProof();
        $clientId = $this->deviceClient();
        $codes = json_decode((string) $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $clientId, 'scope' => 'library'])->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $web = new SignedDpopProof();
        $login = $this->login($web);
        $denial = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'deny']);
        self::assertSame(200, $denial->getStatusCode(), (string) $denial->getContent());

        [$denied] = $this->pollDevice($tv, $clientId, $codes['device_code'], $this->nonce());
        self::assertSame(['access_denied', 400], [$denied['error'], $denied['status']]);
        $again = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'approve']);
        self::assertSame(400, $again->getStatusCode(), 'A decided request cannot be approved afterwards.');
    }

    /**
     * The built-in TV device client that `app:auth:setup-clients` seeds is public: it starts the
     * device flow with its public ID alone, and the user's approval gives it every scope it
     * requests. Running the command again seeds no second one.
     */
    public function testTheSeededTvDeviceClientSignsInWithoutASecret(): void
    {
        $setup = new CommandTester(new Application($this->kernel)->find('app:auth:setup-clients'));
        $this->clients[] = SetupClientsCommand::TV_DEVICE_PUBLIC_ID;
        $setup->execute([]);
        $setup->assertCommandIsSuccessful($setup->getDisplay());
        $setup->execute([]);
        $setup->assertCommandIsSuccessful($setup->getDisplay());
        self::assertSame([['device_client' => true, 'confidential' => false, 'first_party' => false, 'token_endpoint_auth_method' => 'none']], $this->connection->fetchAllAssociative(
            'SELECT device_client, confidential, first_party, token_endpoint_auth_method FROM oauth_clients WHERE public_id = ?',
            [SetupClientsCommand::TV_DEVICE_PUBLIC_ID],
        ));

        $tv = new SignedDpopProof();
        $authorization = $this->send('POST', '/api/oauth/device/authorize', form: [
            'client_id' => SetupClientsCommand::TV_DEVICE_PUBLIC_ID,
            'scope' => SetupClientsCommand::TV_DEVICE_SCOPES,
        ]);
        self::assertSame(200, $authorization->getStatusCode(), (string) $authorization->getContent());
        $codes = json_decode((string) $authorization->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $approval = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'approve']);
        self::assertSame(200, $approval->getStatusCode(), (string) $approval->getContent());

        [$tokens] = $this->pollDevice($tv, SetupClientsCommand::TV_DEVICE_PUBLIC_ID, $codes['device_code'], $this->nonce());
        self::assertSame(200, $tokens['status'], json_encode($tokens, JSON_THROW_ON_ERROR));
        self::assertTokenResponse($tokens, SetupClientsCommand::TV_DEVICE_SCOPES);
        self::assertSame(200, $this->devices($tokens['access_token'], $tv)->getStatusCode());
    }

    public function testTheFirstPartyClientCannotStartTheDeviceFlow(): void
    {
        $response = $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $this->spaClientId(), 'scope' => 'library']);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('unauthorized_client', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']);
    }

    /**
     * Revocation needs no scope: a TV signs itself out by revoking its own chain, which ends the
     * chain's tokens and, after the commit, its live connections. A refresh token of another
     * member is answered alike and stays live.
     */
    public function testADelegatedTokenRevokesItsOwnChainButNotAnotherMembersToken(): void
    {
        $member = User::register(
            new Email('grant-path-member-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app'),
            password_hash(self::PASSWORD, PASSWORD_BCRYPT),
            'Grant path member',
        );
        $member->verifyEmail();
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $users->save($member);
        try {
            $memberKey = new SignedDpopProof();
            $memberLogin = $this->login($memberKey, user: $member);
            [$tv, $clientId, $tokens, $nonce] = $this->deviceTokens();

            $foreign = $this->asUser($tokens['access_token'], $tv, 'POST', '/api/oauth/revoke', json: ['token' => $memberLogin['refreshToken'], 'tokenTypeHint' => 'refresh_token']);
            self::assertSame(200, $foreign->getStatusCode(), (string) $foreign->getContent());
            $memberRefresh = $this->refresh($memberLogin['refreshToken'], $memberKey, $memberLogin['nonce']);
            self::assertSame(200, $memberRefresh->getStatusCode(), (string) $memberRefresh->getContent());

            $offset = RecordingLiveConnections::size(self::$sharedDirectory);
            $own = $this->asUser($tokens['access_token'], $tv, 'POST', '/api/oauth/revoke', json: ['token' => $tokens['refresh_token'], 'tokenTypeHint' => 'refresh_token']);
            self::assertSame(200, $own->getStatusCode(), (string) $own->getContent());

            self::assertSame([[self::claims($tokens['access_token'])['jti']]], RecordingLiveConnections::closedAccessTokens(self::$sharedDirectory, (int) getmypid(), $offset));
            self::assertSame(401, $this->devices($tokens['access_token'], $tv)->getStatusCode());
            [$refresh] = $this->tokenRequest($tv, $nonce, ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']]);
            self::assertSame('invalid_grant', $refresh['error']);
        } finally {
            $this->removeUserFixture($member);
        }
    }

    public function testOnlyDeviceClientsMayStartTheDeviceFlow(): void
    {
        $response = $this->send('POST', '/api/oauth/device/authorize', json: ['client_id' => $this->publicClient()]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('unauthorized_client', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']);
    }

    /**
     * Baander's own client never starts an authorization request: while its user is signed
     * in, an anonymous push naming it with the pusher's key is refused and stores nothing
     * that a consent page could approve.
     */
    public function testAnAnonymousPushNamingTheFirstPartyClientIsRefusedAndStoresNothing(): void
    {
        $this->login(new SignedDpopProof());
        $pushedBefore = $this->pushedRequestsOf($this->spaClientId());

        $response = $this->send('POST', '/api/oauth/par', form: [
            ...$this->pushParameters($this->spaClientId(), self::pkcePair()[1], 'pusher-state'),
            'dpop_jkt' => new SignedDpopProof()->thumbprint(),
        ]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('unauthorized_client', $error['error']);
        self::assertArrayNotHasKey('request_uri', $error);
        self::assertSame($pushedBefore, $this->pushedRequestsOf($this->spaClientId()), 'No pushed request is stored for the first-party client.');
    }

    /** @return iterable<string, array{string}> */
    public static function tokenEndpointGrants(): iterable
    {
        yield 'refresh token' => ['refresh_token'];
        yield 'authorization code' => ['authorization_code'];
        yield 'device code' => ['urn:ietf:params:oauth:grant-type:device_code'];
    }

    /** The first-party client refreshes at /api/auth/refresh only; the token endpoint refuses it every grant. */
    #[DataProvider('tokenEndpointGrants')]
    public function testTheTokenEndpointRefusesTheFirstPartyClientEveryGrant(string $grantType): void
    {
        $key = new SignedDpopProof();
        $login = $this->login($key);
        [$verifier] = self::pkcePair();
        $form = match ($grantType) {
            'refresh_token' => ['refresh_token' => $login['refreshToken']],
            'authorization_code' => ['code' => str_repeat('c', 80), 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier],
            default => ['device_code' => str_repeat('d', 80)],
        };

        [$answer] = $this->tokenRequest($key, $login['nonce'], ['grant_type' => $grantType, 'client_id' => $this->spaClientId(), ...$form]);

        self::assertSame(['unauthorized_client', 400], [$answer['error'] ?? null, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('access_token', $answer);
    }

    /**
     * Authorization code with mandatory S256 PKCE from a pushed request, through the production
     * firewall: the client pushes the request with a proof from its key, the web app's consent
     * page looks it up, sends the approval and navigates to the returned URI, and the client
     * exchanges the code with a proof from the same key.
     */
    public function testAuthorizationCodeGrantRequiresTheMatchingVerifier(): void
    {
        $clientId = $this->publicClient();
        [$verifier, $challenge] = self::pkcePair();
        $app = new SignedDpopProof();
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $requestUri = $this->push($clientId, $challenge, proof: $app);

        $check = $this->asUser($login['accessToken'], $web, 'GET', '/api/oauth/authorize', query: ['client_id' => $clientId, 'request_uri' => $requestUri]);
        self::assertSame(200, $check->getStatusCode(), (string) $check->getContent());
        self::assertStringContainsString('no-store', (string) $check->headers->get('Cache-Control'));
        self::assertSame([
            'client_id' => $clientId,
            'client_name' => 'Grant path player',
            'client_type' => 'public',
            'scopes' => ['library'],
            'redirect_uri' => self::REDIRECT,
        ], json_decode((string) $check->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM oauth_auth_codes WHERE user_id = ?', [$this->user->getId()->toString()]), 'Checking issues no code.');

        $redirect = $this->decide($login['accessToken'], $web, ['client_id' => $clientId, 'request_uri' => $requestUri, 'decision' => 'approve']);
        self::assertSame('state-123', $redirect['state']);
        self::assertSame('https://baander.app', $redirect['iss']);
        self::assertArrayHasKey('code', $redirect);

        $exchange = ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $redirect['code'], 'redirect_uri' => self::REDIRECT];
        [$missing, $nonce] = $this->tokenRequest($app, $this->nonce(), $exchange);
        self::assertSame(['invalid_grant', 400], [$missing['error'], $missing['status']]);
        [$wrong, $nonce] = $this->tokenRequest($app, $nonce, [...$exchange, 'code_verifier' => strrev($verifier)]);
        self::assertSame('invalid_grant', $wrong['error']);

        [$tokens, $nonce] = $this->tokenRequest($app, $nonce, [...$exchange, 'code_verifier' => $verifier]);
        self::assertSame(200, $tokens['status'], json_encode($tokens, JSON_THROW_ON_ERROR));
        self::assertTokenResponse($tokens, 'library');
        self::assertSame(['jkt' => $app->thumbprint()], self::claims($tokens['access_token'])['cnf']);
        self::assertSame($app->thumbprint(), $this->storedBinding(self::claims($tokens['access_token'])['jti']));
        self::assertSame('authorization_code', $this->storedGrant(self::claims($tokens['access_token'])['jti']));
        self::assertSame(200, $this->devices($tokens['access_token'], $app)->getStatusCode());

        [$replay] = $this->tokenRequest($app, $nonce, [...$exchange, 'code_verifier' => $verifier]);
        self::assertSame('invalid_grant', $replay['error'], 'A code is redeemed once.');
        self::assertSame(401, $this->me($tokens['access_token'], $app)->getStatusCode(), 'Presenting the redeemed code again ends the chain it started.');
    }

    /** RFC 9449 section 10.1: the dpop_jkt parameter alone binds the code to the key it names. */
    public function testAPushWithOnlyTheDpopJktParameterBindsTheCodeToThatKey(): void
    {
        $clientId = $this->publicClient();
        [$verifier, $challenge] = self::pkcePair();
        $app = new SignedDpopProof();
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $requestUri = $this->push($clientId, $challenge, dpopJkt: $app->thumbprint());

        $redirect = $this->decide($login['accessToken'], $web, ['client_id' => $clientId, 'request_uri' => $requestUri, 'decision' => 'approve']);
        [$tokens] = $this->tokenRequest($app, $this->nonce(), [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $redirect['code'],
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
        ]);

        self::assertSame(200, $tokens['status'], json_encode($tokens, JSON_THROW_ON_ERROR));
        self::assertSame(['jkt' => $app->thumbprint()], self::claims($tokens['access_token'])['cnf']);
    }

    public function testACodeExchangedWithAProofFromAnotherKeyIsRejected(): void
    {
        $clientId = $this->publicClient();
        [$verifier, $challenge] = self::pkcePair();
        $app = new SignedDpopProof();
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $requestUri = $this->push($clientId, $challenge, proof: $app);
        $redirect = $this->decide($login['accessToken'], $web, ['client_id' => $clientId, 'request_uri' => $requestUri, 'decision' => 'approve']);
        $exchange = [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $redirect['code'],
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
        ];

        [$foreign, $nonce] = $this->tokenRequest(new SignedDpopProof(), $this->nonce(), $exchange);
        self::assertSame(['invalid_grant', 400], [$foreign['error'], $foreign['status']]);

        [$tokens] = $this->tokenRequest($app, $nonce, $exchange);
        self::assertSame(200, $tokens['status'], 'The refused exchange left the code unredeemed for its key.');
    }

    public function testACodeExchangedAfterItsSixtySecondLifetimeIsRejected(): void
    {
        $clientId = $this->publicClient();
        [$verifier, $challenge] = self::pkcePair();
        $app = new SignedDpopProof();
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $requestUri = $this->push($clientId, $challenge, proof: $app);
        $redirect = $this->decide($login['accessToken'], $web, ['client_id' => $clientId, 'request_uri' => $requestUri, 'decision' => 'approve']);
        // The code was issued 61 seconds ago.
        $this->connection->executeStatement(
            "UPDATE oauth_auth_codes SET created_at = created_at - interval '61 seconds', expires_at = expires_at - interval '61 seconds' WHERE code_id = ?",
            [hash('sha256', $redirect['code'])],
        );

        [$late] = $this->tokenRequest($app, $this->nonce(), [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $redirect['code'],
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
        ]);

        self::assertSame(['invalid_grant', 400], [$late['error'], $late['status']]);
    }

    public function testDenialSendsAccessDeniedWithThePushedStateToTheClient(): void
    {
        $clientId = $this->publicClient();
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $requestUri = $this->push($clientId, self::pkcePair()[1], dpopJkt: new SignedDpopProof()->thumbprint(), state: 'denied-state');

        $redirect = $this->decide($login['accessToken'], $web, ['client_id' => $clientId, 'request_uri' => $requestUri, 'decision' => 'deny', 'state' => 'browser-state']);

        self::assertSame('access_denied', $redirect['error']);
        self::assertSame('denied-state', $redirect['state']);
        self::assertSame('https://baander.app', $redirect['iss']);
        self::assertArrayNotHasKey('code', $redirect);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM oauth_auth_codes WHERE user_id = ?', [$this->user->getId()->toString()]));
    }

    /** The plain PKCE method is refused at the push, where the client reads the error itself. */
    public function testAPushWithThePlainPkceMethodIsRejected(): void
    {
        $response = $this->send('POST', '/api/oauth/par', form: [
            ...$this->pushParameters($this->publicClient(), str_repeat('p', 43), 'plain-state'),
            'code_challenge_method' => 'plain',
            'dpop_jkt' => new SignedDpopProof()->thumbprint(),
        ]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('invalid_request', $error['error']);
        self::assertArrayNotHasKey('redirect_uri', $error);
    }

    /** RFC 6749 section 4.1.2.1: an invalid client or pushed request is shown, never redirected. */
    public function testAnUnknownClientOrRequestUriIsNeverRedirected(): void
    {
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $clientId = $this->publicClient();
        $requestUri = $this->push($clientId, self::pkcePair()[1], dpopJkt: new SignedDpopProof()->thumbprint());
        $unknown = 'urn:ietf:params:oauth:request_uri:' . str_repeat('u', 80);

        foreach ([['unknown_client_000001', $requestUri], [$clientId, $unknown]] as [$client, $uri]) {
            foreach ([['GET', null], ['POST', ['client_id' => $client, 'request_uri' => $uri, 'decision' => 'approve']], ['POST', ['client_id' => $client, 'request_uri' => $uri, 'decision' => 'deny']]] as [$method, $json]) {
                $query = $method === 'GET' ? ['client_id' => $client, 'request_uri' => $uri] : [];
                $response = $this->asUser($login['accessToken'], $web, $method, '/api/oauth/authorize', json: $json, query: $query);
                self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
                $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertContains($error['error'], ['invalid_client', 'invalid_request_uri']);
                self::assertArrayNotHasKey('redirect_uri', $error);
                self::assertFalse($response->headers->has('Location'));
            }
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM oauth_auth_codes WHERE user_id = ?', [$this->user->getId()->toString()]));
    }

    public function testAuthorizationRequiresASignedInUser(): void
    {
        $reference = ['client_id' => $this->publicClient(), 'request_uri' => 'urn:ietf:params:oauth:request_uri:' . str_repeat('s', 80)];

        self::assertSame(401, $this->send('GET', '/api/oauth/authorize', query: $reference)->getStatusCode());
        self::assertSame(401, $this->send('POST', '/api/oauth/authorize', json: [...$reference, 'decision' => 'approve'])->getStatusCode());
    }

    public function testDeviceAuthorizationErrorsAreOAuthErrors(): void
    {
        $missing = $this->send('POST', '/api/oauth/device/authorize', form: ['scope' => 'library']);
        self::assertSame(400, $missing->getStatusCode(), (string) $missing->getContent());
        self::assertSame('invalid_request', json_decode((string) $missing->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']);

        $unknown = $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => 'unknown_client_000001']);
        self::assertSame(401, $unknown->getStatusCode());
        self::assertSame('invalid_client', json_decode((string) $unknown->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']);
    }

    public function testDeviceVerificationNamesTheReasonForAnUnusableCode(): void
    {
        $web = new SignedDpopProof();
        $login = $this->login($web);

        $unknown = $this->asUser($login['accessToken'], $web, 'GET', '/api/oauth/device/verify', query: ['user_code' => 'BCDF-GHJK']);
        self::assertSame(400, $unknown->getStatusCode());
        self::assertSame('invalid_user_code', json_decode((string) $unknown->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['details']['reason']);

        $codes = json_decode((string) $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $this->deviceClient(), 'scope' => 'library'])->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $denial = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'deny']);
        self::assertSame('denied', json_decode((string) $denial->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['decision']);
        $decided = $this->asUser($login['accessToken'], $web, 'GET', '/api/oauth/device/verify', query: ['user_code' => $codes['user_code']]);
        self::assertSame('device_already_processed', json_decode((string) $decided->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['details']['reason']);
    }

    /** @return array{string, string} a PKCE code verifier and its S256 challenge */
    private static function pkcePair(): array
    {
        $verifier = rtrim(strtr(random_bytes(48) |> base64_encode(...), '+/', '-_'), '=');

        return [$verifier, rtrim(strtr(hash('sha256', $verifier, true) |> base64_encode(...), '+/', '-_'), '=')];
    }

    /** @return array<string, string> */
    private function pushParameters(string $clientId, string $challenge, string $state): array
    {
        return [
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT,
            'scope' => 'library admin', 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ];
    }

    /**
     * Pushes an authorization request bound to a key through a nonce-bearing proof, the dpop_jkt
     * parameter, or both, and answers its request URI.
     */
    private function push(string $clientId, string $challenge, ?SignedDpopProof $proof = null, ?string $dpopJkt = null, string $state = 'state-123'): string
    {
        $form = $this->pushParameters($clientId, $challenge, $state);
        if ($dpopJkt !== null) {
            $form['dpop_jkt'] = $dpopJkt;
        }
        $headers = $proof === null ? [] : ['DPoP' => $proof->createWithNonce('POST', self::ORIGIN . '/api/oauth/par', $this->nonce())];
        $response = $this->send('POST', '/api/oauth/par', form: $form, headers: $headers);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame($proof !== null, $response->headers->has('DPoP-Nonce'), 'A verified proof earns the next nonce.');
        $answer = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(300, $answer['expires_in']);

        return $answer['request_uri'];
    }

    /**
     * @param array<string, string> $body
     * @return array<string, string> the query parameters of the redirect URI the page navigates to
     */
    private function decide(string $accessToken, SignedDpopProof $key, array $body): array
    {
        $response = $this->asUser($accessToken, $key, 'POST', '/api/oauth/authorize', json: $body);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertFalse($response->headers->has('Location'), 'The page navigates; the API never redirects.');
        $answer = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['redirect_uri'], array_keys($answer));
        self::assertStringStartsWith(self::REDIRECT . '?', $answer['redirect_uri']);
        parse_str((string) parse_url($answer['redirect_uri'], PHP_URL_QUERY), $redirect);

        /** @var array<string, string> $redirect */
        return $redirect;
    }

    /** @param array<string, mixed> $tokens */
    private static function assertTokenResponse(array $tokens, string $scope): void
    {
        self::assertSame(['access_token', 'token_type', 'expires_in', 'refresh_token', 'scope', 'status'], array_keys($tokens), 'RFC 6749 section 5.1 body, no envelope.');
        self::assertSame('DPoP', $tokens['token_type']);
        self::assertSame(3600, $tokens['expires_in']);
        self::assertIsString($tokens['refresh_token']);
        self::assertSame($scope, $tokens['scope']);
    }

    /**
     * Tokens the device grant issued to a fresh device client for the signed-in user.
     *
     * @return array{SignedDpopProof, string, array<string, mixed>, string}
     */
    private function deviceTokens(): array
    {
        $tv = new SignedDpopProof();
        $clientId = $this->deviceClient();
        $codes = json_decode((string) $this->send('POST', '/api/oauth/device/authorize', form: ['client_id' => $clientId, 'scope' => 'library'])->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $web = new SignedDpopProof();
        $login = $this->login($web);
        $approval = $this->asUser($login['accessToken'], $web, 'POST', '/api/oauth/device/approve', json: ['userCode' => $codes['user_code'], 'decision' => 'approve']);
        self::assertSame(200, $approval->getStatusCode(), (string) $approval->getContent());
        [$tokens, $nonce] = $this->pollDevice($tv, $clientId, $codes['device_code'], $this->nonce());
        self::assertSame(200, $tokens['status'], json_encode($tokens, JSON_THROW_ON_ERROR));

        return [$tv, $clientId, $tokens, $nonce];
    }

    private function changePassword(string $accessToken, SignedDpopProof $key): void
    {
        $change = $this->asUser($accessToken, $key, 'PUT', '/api/auth/me/password', json: [
            'currentPassword' => self::PASSWORD,
            'newPassword' => 'grant-path-changed-password',
        ]);
        self::assertSame(200, $change->getStatusCode(), (string) $change->getContent());
    }

    /** Pushed authorization requests stored for the client with the given public ID. */
    private function pushedRequestsOf(string $clientId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT count(*) FROM oauth_pushed_authorization_requests r JOIN oauth_clients c ON c.id = r.client_id WHERE c.public_id = ?',
            [$clientId],
        );
    }

    private function spaClientId(): string
    {
        $spaClientId = $this->kernel->getContainer()->getParameter('auth.spa_client_id');
        self::assertIsString($spaClientId);

        return $spaClientId;
    }

    /** Access tokens issued to the client with the given public ID. */
    private function issuedTo(string $clientId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT count(*) FROM oauth_access_tokens a JOIN oauth_clients c ON c.id = a.client_id WHERE c.public_id = ?',
            [$clientId],
        );
    }

    private function deviceClient(): string
    {
        return $this->client('Grant path TV', [], deviceClient: true);
    }

    private function publicClient(): string
    {
        return $this->client('Grant path player', [self::REDIRECT]);
    }

    /** @param list<string> $redirectUris */
    private function client(string $name, array $redirectUris, bool $deviceClient = false): string
    {
        $publicId = new PublicId();
        $this->manager->persist(new ClientEntity($publicId, $name, json_encode($redirectUris, JSON_THROW_ON_ERROR), deviceClient: $deviceClient));
        $this->manager->flush();
        $this->clients[] = $publicId->toString();

        return $publicId->toString();
    }

    /** @return array{array<string, mixed>, string} the decoded answer with its status, and the next nonce */
    private function pollDevice(SignedDpopProof $key, string $clientId, string $deviceCode, string $nonce, ?string $fingerprint = null): array
    {
        return $this->tokenRequest($key, $nonce, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'client_id' => $clientId,
            'device_code' => $deviceCode,
        ], $fingerprint);
    }

    /**
     * @param array<string, string> $form
     * @return array{array<string, mixed>, string} the decoded answer with its status, and the next nonce
     */
    private function tokenRequest(SignedDpopProof $key, string $nonce, array $form, ?string $fingerprint = null): array
    {
        $headers = ['DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/oauth/token', $nonce)];
        if ($fingerprint !== null) {
            $headers[BaanderHeader::ClientFingerprint->value] = $fingerprint;
        }
        $response = $this->send('POST', '/api/oauth/token', form: $form, headers: $headers);
        $next = $response->headers->get('DPoP-Nonce');
        self::assertIsString($next, 'Every token endpoint answer carries the next nonce.');
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        return [[...json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR), 'status' => $response->getStatusCode()], $next];
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $query
     */
    private function asUser(string $accessToken, SignedDpopProof $key, string $method, string $path, ?array $json = null, array $query = []): Response
    {
        // RFC 9449 section 4.2: htu excludes the query.
        $uri = self::ORIGIN . $path;

        return $this->send($method, $path, json: $json, query: $query, headers: [
            'Authorization' => 'DPoP ' . $accessToken,
            'DPoP' => $key->create($method, $uri, $accessToken),
        ]);
    }

    /** @return array{accessToken: string, refreshToken: string, nonce: string} */
    private function login(SignedDpopProof $key, ?string $fingerprint = null, ?User $user = null): array
    {
        $headers = ['DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login', $this->nonce())];
        if ($fingerprint !== null) {
            $headers[BaanderHeader::ClientFingerprint->value] = $fingerprint;
        }
        $response = $this->send('POST', '/api/auth/login', json: [
            'email' => ($user ?? $this->user)->getEmail(),
            'password' => self::PASSWORD,
        ], headers: $headers);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $nonce = $response->headers->get('DPoP-Nonce');
        self::assertIsString($nonce);

        return ['accessToken' => $data['accessToken'], 'refreshToken' => $data['refreshToken'], 'nonce' => $nonce];
    }

    private function refresh(string $refreshToken, SignedDpopProof $key, string $nonce): Response
    {
        return $this->send('POST', '/api/auth/refresh', json: ['refreshToken' => $refreshToken], headers: [
            'DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/refresh', $nonce),
        ]);
    }

    /** Nonces are single-use and endpoint-independent; a nonce-less proof yields a fresh challenge. */
    private function nonce(): string
    {
        $probe = new SignedDpopProof();
        $response = $this->send('POST', '/api/auth/refresh', json: ['refreshToken' => 'nonce-probe-' . (random_bytes(8) |> bin2hex(...))], headers: [
            'DPoP' => $probe->create('POST', self::ORIGIN . '/api/auth/refresh', 'no-access-token'),
        ]);
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $nonce = $response->headers->get('DPoP-Nonce');
        self::assertIsString($nonce);

        return $nonce;
    }

    private function me(string $accessToken, SignedDpopProof $key, ?string $fingerprint = null): Response
    {
        return $this->getWithToken('/api/auth/me', $accessToken, $key, $fingerprint);
    }

    /** A route a delegated `library` token reaches: the user's devices. */
    private function devices(string $accessToken, SignedDpopProof $key, ?string $fingerprint = null): Response
    {
        return $this->getWithToken('/api/devices', $accessToken, $key, $fingerprint);
    }

    private function getWithToken(string $path, string $accessToken, SignedDpopProof $key, ?string $fingerprint): Response
    {
        $headers = [
            'Authorization' => 'DPoP ' . $accessToken,
            'DPoP' => $key->create('GET', self::ORIGIN . $path, $accessToken),
        ];
        if ($fingerprint !== null) {
            $headers[BaanderHeader::ClientFingerprint->value] = $fingerprint;
        }

        return $this->send('GET', $path, headers: $headers);
    }

    private function registerPasskey(): WebAuthnTestCredential
    {
        $credential = new WebAuthnTestCredential($this->user->getPublicId()->toString(), GrantPathOAuthKernel::RELYING_PARTY);
        $passkeys = $this->kernel->getContainer()->get('oauth.acceptance.passkeys');
        self::assertInstanceOf(PasskeyRepositoryInterface::class, $passkeys);
        $passkeys->save($credential->passkey(), $this->user->getId());

        return $credential;
    }

    /** @return array{challengeKey: string, response: array<string, mixed>} */
    private function passkeyAssertion(WebAuthnTestCredential $credential): array
    {
        $options = $this->send('POST', '/api/auth/passkey/authenticate/options');
        self::assertSame(200, $options->getStatusCode(), (string) $options->getContent());
        $data = json_decode((string) $options->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertIsString($data['challengeKey']);
        self::assertIsString($data['options']['challenge']);

        return ['challengeKey' => $data['challengeKey'], 'response' => $credential->assert($data['options']['challenge'], self::ORIGIN)];
    }

    /** @param array{challengeKey: string, response: array<string, mixed>} $assertion */
    private function passkeyLogin(array $assertion, ?string $proof): Response
    {
        return $this->send('POST', '/api/auth/login/passkey', json: $assertion, headers: $proof === null ? [] : ['DPoP' => $proof]);
    }

    private function storedPassword(): string
    {
        $hash = $this->connection->fetchOne('SELECT password FROM users WHERE id = ?', [$this->user->getId()->toString()]);
        self::assertIsString($hash);

        return $hash;
    }

    /** The sign-in grant stored with the access token. */
    private function storedGrant(string $tokenId): string
    {
        $grant = $this->connection->fetchOne('SELECT grant_type FROM oauth_access_tokens WHERE token_id = ?', [$tokenId]);
        self::assertIsString($grant, 'The issued access token must be persisted.');

        return $grant;
    }

    private function storedBinding(string $tokenId): ?string
    {
        $binding = $this->connection->fetchOne('SELECT dpop_jkt FROM oauth_access_tokens WHERE token_id = ?', [$tokenId]);
        self::assertNotFalse($binding, 'The issued access token must be persisted.');

        return $binding;
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $form
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function send(string $method, string $path, ?array $json = null, array $form = [], array $query = [], array $headers = []): Response
    {
        $server = ['REMOTE_ADDR' => $this->ip, 'HTTP_ACCEPT' => 'application/json'];
        if ($json !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $request = Request::create(
            self::ORIGIN . $path . ($query === [] ? '' : '?' . http_build_query($query)),
            $method,
            $form,
            server: $server,
            content: $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR),
        );
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /** @return array<string, mixed> */
    private static function claims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts);

        return json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
    }
}
