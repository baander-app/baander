<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\TvDeviceClient;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\AccessTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigning;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\FirstPartyOAuthClient;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Auth\LeadingZeroDpopKey;
use App\Tests\Fixtures\Auth\ProductionOAuthKernel;
use App\Tests\Fixtures\Auth\SecuritySurfaceOAuthKernel;
use App\Auth\Application\DTO\StoredWebSocketTicket;
use App\Auth\Application\DTO\WebSocketIdentity;
use App\Auth\Application\Exception\WebSocketTicketUnavailableException;
use App\Auth\Application\Port\WebSocketTicketRedeemerInterface;
use App\Auth\Application\Port\WebSocketTicketStoreInterface;
use App\Auth\Application\Port\WebSocketTokenStatusInterface;
use App\Auth\Infrastructure\Cache\RedisWebSocketTicketStore;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Production firewall/authenticators/listeners and actual PostgreSQL/Redis; no TestAuthenticator.
 * Access tokens are tagged with HMAC, the default; {@see OAuthFirewallAcceptanceInRsaModeTest}
 * runs every case with an RSA key pair.
 */
class OAuthFirewallAcceptanceTest extends TestCase
{
    /** @var array<string, string> the kernel directory of each signing mode, shared by its cases */
    private static array $sharedDirectories = [];
    /** @var array<string, AccessTokenTestKey> */
    private static array $sharedKeys = [];
    private string $directory;
    private AccessTokenTestKey $key;
    private ProductionOAuthKernel $kernel;
    private EntityManagerInterface $manager;
    private User $user;
    private ClientEntity $client;
    private AccessTokenEntity $token;
    private SignedDpopProof $proof;

    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::$sharedDirectories);
        self::$sharedDirectories = [];
        self::$sharedKeys = [];
        parent::tearDownAfterClass();
    }

    protected function signing(): AccessTokenSigning
    {
        return AccessTokenSigning::Hmac;
    }

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        $signing = $this->signing();
        if (!isset(self::$sharedDirectories[$signing->value])) {
            $directory = sys_get_temp_dir() . '/baander-oauth-firewall-' . (random_bytes(8) |> bin2hex(...));
            self::assertTrue(mkdir($directory, 0700));
            self::$sharedDirectories[$signing->value] = $directory;
            self::$sharedKeys[$signing->value] = AccessTokenTestKey::create($directory, $signing);
        }
        $this->directory = self::$sharedDirectories[$signing->value];
        $this->key = self::$sharedKeys[$signing->value];
        $this->kernel = new SecuritySurfaceOAuthKernel($this->directory, $url, $signing);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        self::assertSame('prod', $container->getParameter('kernel.environment'));
        $manager = $container->get('oauth.acceptance.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $this->manager = $manager;
        $users = $container->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $this->user = User::register(new Email('oauth-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app'), 'test-only-password', 'OAuth acceptance user');
        $this->user->verifyEmail();
        $users->save($this->user);
        $userEntity = $this->manager->find(UserEntity::class, $this->user->getId());
        self::assertInstanceOf(UserEntity::class, $userEntity);
        // The web app's own client: a password sign-in's tokens are first-party and carry the user's roles.
        $this->client = FirstPartyOAuthClient::entity($container, $this->manager);
        $this->proof = new SignedDpopProof();
        $this->token = FirstPartyOAuthClient::accessToken(
            $container,
            $this->manager,
            $userEntity,
            SignInGrant::Password,
            $this->proof->thumbprint(),
        );
        $this->manager->persist($this->token);
        $this->manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->manager, $this->user, $this->token, $this->client) && $this->manager->isOpen()) {
            // A pool release clears the EntityManager and detaches the rows setUp persisted.
            $token = $this->manager->find(AccessTokenEntity::class, $this->token->getId());
            $user = $this->manager->find(UserEntity::class, $this->user->getId());
            if ($token !== null) {
                $this->manager->remove($token);
            }
            if ($user !== null) {
                $this->manager->remove($user);
            }
            $this->manager->flush();
            $this->manager->close();
        }
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        parent::tearDown();
    }

    public function testBoundProofReconstructsActualUserThroughProductionFirewall(): void
    {
        $jwt = $this->accessJwt();
        $response = $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt));

        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->user->getEmail(), $data['data']['email']);
        self::assertSame($this->user->getPublicId()->toString(), $data['data']['publicId']);
        self::assertArrayNotHasKey('uuid', $data['data']);
        self::assertStringNotContainsString($this->user->getId()->toString(), $response->getContent());
    }

    public function testInternalUuidSubjectIsRejectedDespiteValidSignatureAndProof(): void
    {
        $jwt = $this->accessJwt(subject: $this->user->getId()->toString());
        $response = $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt));

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('AUTH_INVALID_TOKEN', $data['error']['code']);
    }

    public function testLeadingZeroEcCoordinateWorksThroughProductionFirewall(): void
    {
        $this->proof = new SignedDpopProof(LeadingZeroDpopKey::PEM);
        $this->token->setDpopJkt($this->proof->thumbprint());
        $this->manager->flush();
        $jwt = $this->accessJwt();
        $response = $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testMalformedEcPointIsRejectedWith403ThroughProductionFirewall(): void
    {
        $jwt = $this->accessJwt();
        $jwk = ['kty' => 'EC', 'crv' => 'P-256', 'x' => SignedDpopProof::encode("\x01"), 'y' => SignedDpopProof::encode("\x02")];
        $response = $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt, $jwk));

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return iterable<string, array{string, int}> */
    public static function invalidPresentations(): iterable
    {
        yield 'missing proof' => ['missing', 403];
        yield 'different proof key' => ['wrong-key', 403];
        yield 'wrong audience' => ['audience', 401];
        yield 'revoked token' => ['revoked', 401];
        yield 'proof for an origin the deployment does not answer on' => ['origin', 403];
    }

    #[DataProvider('invalidPresentations')]
    public function testProductionFirewallRejectsInvalidPresentation(string $kind, int $status): void
    {
        if ($kind === 'revoked') {
            $this->token->revoke();
            $this->manager->flush();
        }
        $jwt = $this->accessJwt($kind === 'audience' ? 'https://other.baander.app' : 'https://baander.app');
        $proof = $kind === 'wrong-key' ? new SignedDpopProof() : $this->proof;
        $proofUri = $kind === 'origin' ? 'https://foreign.baander.app/api/auth/me' : 'https://baander.app/api/auth/me';
        $header = $kind === 'missing' ? null : $proof->create('GET', $proofUri, $jwt);
        $response = $this->request($jwt, $header, $kind === 'origin' ? $proofUri : 'https://baander.app/api/auth/me');

        self::assertSame($status, $response->getStatusCode(), $response->getContent());
    }

    /**
     * The reason tells the app what its user can mend. The message stays the general one, and any other
     * refused proof names no reason.
     *
     * @return iterable<string, array{int, string, string|null}>
     */
    public static function refusedProofs(): iterable
    {
        yield 'a clock that is an hour behind' => [-3600, 'https://baander.app', 'dpop_wrong_time'];
        yield 'a clock that is an hour ahead' => [3600, 'https://baander.app', 'dpop_wrong_time'];
        yield 'an address that the server does not have' => [0, 'https://foreign.baander.app', 'dpop_foreign_address'];
        yield 'another path' => [0, 'https://baander.app/music', 'dpop_foreign_address'];
        yield 'another token' => [0, 'https://baander.app', null];
    }

    #[DataProvider('refusedProofs')]
    public function testARefusedProofNamesTheClockOrTheAddress(int $clockOffset, string $origin, ?string $reason): void
    {
        $jwt = $this->accessJwt();
        $proof = $this->proof->create('GET', $origin . '/api/auth/me', $reason === null ? 'another-token' : $jwt, issuedAt: time() + $clockOffset);
        $response = $this->request($jwt, $proof);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'];
        self::assertSame($reason, $error['details']['reason'] ?? null);
        self::assertStringNotContainsStringIgnoringCase('DPoP', $error['message']);
    }

    public function testProofReplayIsRejectedThroughProductionRedisCache(): void
    {
        $jwt = $this->accessJwt();
        $proof = $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt);

        self::assertSame(200, $this->request($jwt, $proof)->getStatusCode());
        self::assertSame(403, $this->request($jwt, $proof)->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function profileMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
        yield 'PUT' => ['PUT'];
    }

    #[DataProvider('profileMethods')]
    public function testRevocationRefusesTheNextRequestIncludingAlternateMethods(string $method): void
    {
        $jwt = $this->accessJwt();
        self::assertSame(200, $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt))->getStatusCode());
        $this->token->revoke();
        $this->manager->flush();

        $response = $this->request($jwt, $this->proof->create($method, 'https://baander.app/api/auth/me', $jwt), method: $method);

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertSame('OAuth acceptance user', $users->findByUuid($this->user->getId())?->getName());
    }

    /** @return iterable<string, array{'revoked'|'expired'|'deleted'}> */
    public static function committedTokenRowChanges(): iterable
    {
        yield 'token revoked' => ['revoked'];
        yield 'token expired' => ['expired'];
        yield 'token row deleted' => ['deleted'];
    }

    /** @param 'revoked'|'expired'|'deleted' $change */
    #[DataProvider('committedTokenRowChanges')]
    public function testARequestReadsTheCommittedTokenRowDespiteAStaleManagedToken(string $change): void
    {
        $jwt = $this->accessJwt();
        $external = RecordedConnection::open($this->manager->getConnection()->getParams());
        try {
            match ($change) {
                'revoked' => $external->executeStatement('UPDATE oauth_access_tokens SET revoked=true WHERE token_id=?', [$this->token->getTokenId()]),
                'expired' => $external->executeStatement("UPDATE oauth_access_tokens SET expires_at=clock_timestamp() - INTERVAL '1 second' WHERE token_id=?", [$this->token->getTokenId()]),
                'deleted' => $external->executeStatement('DELETE FROM oauth_access_tokens WHERE token_id=?', [$this->token->getTokenId()]),
            };
        } finally {
            $external->close();
        }
        self::assertFalse($this->token->isRevoked(), 'The identity map must retain its stale token for this regression.');
        self::assertGreaterThan(new \DateTimeImmutable(), $this->token->getExpiryDateTime(), 'The identity map must retain its stale expiry for this regression.');

        $response = $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt));

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
    }

    #[DataProvider('profileMethods')]
    public function testAProofForAnotherMethodCannotReadOrUpdateTheProfile(string $method): void
    {
        $jwt = $this->accessJwt();
        $proofMethod = $method === 'GET' ? 'PUT' : 'GET';
        $response = $this->request($jwt, $this->proof->create($proofMethod, 'https://baander.app/api/auth/me', $jwt), method: $method);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return iterable<string, array{string, string}> */
    public static function protectedRoutes(): iterable
    {
        yield 'user administration read' => ['GET', '/api/admin/users'];
        yield 'user administration write' => ['POST', '/api/admin/users'];
        yield 'library read' => ['GET', '/api/libraries'];
        yield 'library create' => ['POST', '/api/libraries'];
        yield 'playlist read' => ['GET', '/api/playlists/'];
        yield 'playlist create' => ['POST', '/api/playlists/'];
        yield 'server registration' => ['POST', '/api/discovery/register'];
        yield 'pairing code' => ['POST', '/api/discovery/pairing-code'];
        yield 'pairing completion' => ['POST', '/api/discovery/complete-pairing'];
        yield 'pairing QR payload' => ['POST', '/api/discovery/qr-payload/' . '00000000-0000-7000-8000-000000000001'];
    }

    #[DataProvider('protectedRoutes')]
    public function testAnonymousAndRevokedCredentialsCannotReachProtectedRoutes(string $method, string $path): void
    {
        $uri = 'https://baander.app' . $path;
        $request = Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());

        $this->token->revoke();
        $this->manager->flush();
        $jwt = $this->accessJwt();
        $response = $this->request($jwt, $this->proof->create($method, $uri, $jwt), $uri, $method);
        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return iterable<string, array{string, int, bool}> path, status without credentials, whether the pools are released */
    public static function requestsWithoutCredentialsAfterASignedInRequest(): iterable
    {
        $kernels = [
            'pools released after the request, as the web server does' => true,
            'pools never released, as in a kernel outside a coroutine' => false,
        ];
        foreach ($kernels as $kernel => $releasesPools) {
            yield 'user administration, ' . $kernel => ['/api/admin/users', 401, $releasesPools];
            // The profile route is public and answers 404 when nobody is signed in.
            yield 'profile, ' . $kernel => ['/api/auth/me', 404, $releasesPools];
        }
    }

    #[DataProvider('requestsWithoutCredentialsAfterASignedInRequest')]
    public function testARequestWithoutCredentialsIsAnonymousAfterASignedInRequest(string $path, int $status, bool $releasesPools): void
    {
        $jwt = $this->accessJwt();
        $signedIn = $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt));
        self::assertSame(200, $signedIn->getStatusCode(), (string) $signedIn->getContent());
        if ($releasesPools) {
            $this->releasePooledServices();
        }

        $request = Request::create('https://baander.app' . $path);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testAMemberCannotAdministerUsersOrRegisterAServer(): void
    {
        $jwt = $this->accessJwt();
        foreach ([['GET', '/api/admin/users'], ['POST', '/api/admin/users'], ['POST', '/api/discovery/register']] as [$method, $path]) {
            $uri = 'https://baander.app' . $path;
            $response = $this->request($jwt, $this->proof->create($method, $uri, $jwt), $uri, $method);
            self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        }
    }

    /** @return iterable<string, array{'first-party'|'personal-access'|'third-party', SignInGrant, int}> */
    public static function adminTokenClients(): iterable
    {
        yield 'password sign-in of the first-party client' => ['first-party', SignInGrant::Password, 200];
        yield 'passkey sign-in of the first-party client' => ['first-party', SignInGrant::Passkey, 200];
        yield 'first-party client through an authorization code' => ['first-party', SignInGrant::AuthorizationCode, 403];
        yield 'first-party client through a device code' => ['first-party', SignInGrant::DeviceCode, 403];
        yield 'personal access client' => ['personal-access', SignInGrant::AuthorizationCode, 403];
        yield 'third-party client' => ['third-party', SignInGrant::AuthorizationCode, 403];
    }

    /**
     * Only a token of Baander's own client whose chain began with a password or passkey sign-in
     * carries its user's admin role; a token the same administrator granted any other client, or
     * one the first-party client received from a delegated grant, authenticates them as a plain user.
     *
     * @param 'first-party'|'personal-access'|'third-party' $kind
     */
    #[DataProvider('adminTokenClients')]
    public function testOnlyAFirstPartySignInCarriesTheAdministratorsRole(string $kind, SignInGrant $grant, int $status): void
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $admin = User::createByOperator(new Email('oauth-admin-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app'), 'test-only-password', 'OAuth administrator', ['ROLE_USER', 'ROLE_ADMIN']);
        $users->save($admin);
        $adminEntity = $this->manager->find(UserEntity::class, $admin->getId());
        self::assertInstanceOf(UserEntity::class, $adminEntity);
        $client = match ($kind) {
            'first-party' => FirstPartyOAuthClient::entity($this->kernel->getContainer(), $this->manager),
            'personal-access' => new ClientEntity(new PublicId(), 'Administrator scripts', '[]', personalAccessClient: true),
            'third-party' => new ClientEntity(new PublicId(), 'Third-party player', json_encode(['https://baander.app/callback'], JSON_THROW_ON_ERROR)),
        };
        $token = new AccessTokenEntity(
            new Uuid()->toString(),
            $client,
            $grant,
            $adminEntity,
            scopes: $kind === 'first-party' ? [] : ['library', 'playlist'],
            expiresAt: new \DateTimeImmutable('+1 hour'),
        );
        $token->setDpopJkt($this->proof->thumbprint());
        $this->manager->persist($client);
        $this->manager->persist($token);
        $this->manager->flush();
        try {
            $jwt = $this->key->token($token);
            $uri = 'https://baander.app/api/admin/users';
            $response = $this->request($jwt, $this->proof->create('GET', $uri, $jwt), $uri);

            self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        } finally {
            $this->manager->remove($token);
            if ($kind !== 'first-party') {
                $this->manager->remove($client);
            }
            $this->manager->remove($adminEntity);
            $this->manager->flush();
        }
    }

    /** @return iterable<string, array{?string, SignInGrant, list<string>, bool, bool}> */
    public static function televisionTokens(): iterable
    {
        $tv = TvDeviceClient::PUBLIC_ID;
        yield 'an administrator on a television' => [$tv, SignInGrant::DeviceCode, ['library'], true, true];
        yield 'a member on a television' => [$tv, SignInGrant::DeviceCode, ['library'], false, false];
        yield 'an administrator on the TV app of another maker' => [null, SignInGrant::DeviceCode, ['library'], true, false];
        yield 'an administrator through another grant of the client' => [$tv, SignInGrant::AuthorizationCode, ['library'], true, false];
    }

    /**
     * An administrator sees every library without a grant, on a television as elsewhere. The token
     * administers nothing, and shows them no path of a file.
     *
     * @param list<string> $scopes
     */
    #[DataProvider('televisionTokens')]
    public function testAnAdministratorReadsEveryLibraryOnATelevisionAndAdministersNothing(?string $clientId, SignInGrant $grant, array $scopes, bool $administrator, bool $seesTheLibrary): void
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $user = User::createByOperator(new Email('tv-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app'), 'test-only-password', 'Somebody on the sofa', $administrator ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER']);
        $users->save($user);
        $owner = $this->manager->find(UserEntity::class, $user->getId());
        self::assertInstanceOf(UserEntity::class, $owner);
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Films', 'tv-films-' . $suffix, '/media/tv-films-' . $suffix, 'movie', 'local');
        $seeded = $clientId === null ? null : $this->manager->getRepository(ClientEntity::class)->findOneBy(['publicId' => PublicId::fromString($clientId)]);
        $client = $seeded ?? new ClientEntity($clientId === null ? new PublicId() : PublicId::fromString($clientId), 'A television', '[]', deviceClient: true);
        $token = new AccessTokenEntity(new Uuid()->toString(), $client, $grant, $owner, scopes: $scopes, expiresAt: new \DateTimeImmutable('+1 hour'));
        $token->setDpopJkt($this->proof->thumbprint());
        foreach ([$library, $client, $token] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        try {
            $jwt = $this->key->token($token);
            $read = function (string $path) use ($jwt): Response {
                $uri = 'https://baander.app' . $path;

                return $this->request($jwt, $this->proof->create('GET', $uri, $jwt), $uri);
            };

            $libraries = $read('/api/libraries');
            self::assertSame(200, $libraries->getStatusCode(), (string) $libraries->getContent());
            $seen = array_column(json_decode((string) $libraries->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'], null, 'slug');
            self::assertSame($seesTheLibrary, isset($seen[$library->getSlug()]));
            self::assertStringNotContainsString($library->getPath(), (string) $libraries->getContent());
            self::assertSame(403, $read('/api/admin/users')->getStatusCode());
        } finally {
            $this->manager->remove($token);
            if ($seeded === null) {
                $this->manager->remove($client);
            }
            $this->manager->remove($library);
            $this->manager->remove($owner);
            $this->manager->flush();
        }
    }

    /**
     * The first-party client never takes the authorization code grant, so a token of it from that
     * grant was minted around issuance, as a crafted pushed request once allowed. Whatever scopes
     * that request named, the token does not read the user's profile.
     */
    public function testAFirstPartyTokenFromAnAuthorizationCodeKeepsNoScopes(): void
    {
        $userEntity = $this->manager->find(UserEntity::class, $this->user->getId());
        self::assertInstanceOf(UserEntity::class, $userEntity);
        $token = new AccessTokenEntity(
            new Uuid()->toString(),
            $this->client,
            SignInGrant::AuthorizationCode,
            $userEntity,
            scopes: ['profile', 'email', 'library', 'playlist'],
            expiresAt: new \DateTimeImmutable('+1 hour'),
        );
        $token->setDpopJkt($this->proof->thumbprint());
        $this->manager->persist($token);
        $this->manager->flush();
        try {
            $uri = 'https://baander.app/api/auth/me';
            $jwt = $this->key->token($token);
            $exploit = $this->request($jwt, $this->proof->create('GET', $uri, $jwt));
            $signIn = $this->accessJwt();
            $owner = $this->request($signIn, $this->proof->create('GET', $uri, $signIn));

            self::assertSame(403, $exploit->getStatusCode(), (string) $exploit->getContent());
            self::assertSame(200, $owner->getStatusCode(), 'The password sign-in of the same user reads the profile.');
        } finally {
            $this->manager->remove($token);
            $this->manager->flush();
        }
    }

    public function testABoundTokenUnderTheBearerSchemeCannotAuthenticateTheHttpApi(): void
    {
        $jwt = $this->accessJwt();
        $request = Request::create('https://baander.app/api/auth/me');
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testProfileAndFailureResponsesAndApplicationLogsDoNotExposePresentedCredentials(): void
    {
        $logger = $this->kernel->getContainer()->get('oauth.acceptance.auth_logger');
        self::assertInstanceOf(LoggerInterface::class, $logger);
        $marker = 'Security response logging check ' . (random_bytes(8) |> bin2hex(...));
        $logger->warning($marker);
        $jwt = $this->accessJwt();
        $proof = $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt);
        $response = $this->request($jwt, $proof);
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['publicId', 'name', 'email', 'emailVerifiedAt', 'createdAt', 'roles', 'totpEnabled', 'hasPassword', 'guest', 'guestExpiresAt', 'pendingEmail'], array_keys($data['data']));
        $failure = $this->request($jwt, $proof);
        self::assertSame(403, $failure->getStatusCode());
        foreach ([$response, $failure] as $result) {
            $serialized = (string) $result->getContent() . $result->headers;
            foreach ([$jwt, $proof, 'test-only-password'] as $credential) {
                self::assertStringNotContainsString($credential, $serialized);
            }
            self::assertFalse($result->headers->has('Location'));
        }
        $logs = glob($this->kernel->getLogDir() . '/*.log');
        self::assertIsArray($logs);
        self::assertNotEmpty($logs);
        $markerRecorded = false;
        foreach ($logs as $path) {
            $log = file_get_contents($path);
            self::assertIsString($log);
            $markerRecorded = $markerRecorded || str_contains($log, $marker);
            self::assertStringNotContainsString($jwt, $log);
            self::assertStringNotContainsString($proof, $log);
        }
        self::assertTrue($markerRecorded, 'The production auth logger must write to the inspected files.');
    }

    public function testTicketIssuanceRequiresProofPossessionAndRejectsAReplayedProof(): void
    {
        $jwt = $this->accessJwt();
        $uri = 'https://baander.app/api/ws/tickets';
        self::assertSame(403, $this->request($jwt, null, $uri, 'POST', 'https://baander.app')->getStatusCode());
        $wrongKey = new SignedDpopProof();
        self::assertSame(403, $this->request($jwt, $wrongKey->create('POST', $uri, $jwt), $uri, 'POST', 'https://baander.app')->getStatusCode());
        $proof = $this->proof->create('POST', $uri, $jwt);
        $response = $this->request($jwt, $proof, $uri, 'POST', 'https://baander.app');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $data['ticket']);
        $expiry = new \DateTimeImmutable($data['expiresAt']);
        self::assertGreaterThan(time(), $expiry->getTimestamp());
        self::assertLessThanOrEqual(time() + 30, $expiry->getTimestamp());
        self::assertSame(403, $this->request($jwt, $proof, $uri, 'POST', 'https://baander.app')->getStatusCode());
    }

    public function testTicketIssuanceRejectsMissingNullAndForeignOrigins(): void
    {
        $jwt = $this->accessJwt();
        $uri = 'https://baander.app/api/ws/tickets';
        foreach ([null, 'null', 'https://foreign.baander.app', 'https://baander.app/'] as $origin) {
            $response = $this->request($jwt, $this->proof->create('POST', $uri, $jwt), $uri, 'POST', $origin);
            self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        }
    }

    public function testAnUnverifiedAccountReadsItsProfileButGetsNoTicketOrPlaylists(): void
    {
        $entity = $this->manager->find(UserEntity::class, $this->user->getId());
        self::assertInstanceOf(UserEntity::class, $entity);
        $entity->setEmailVerifiedAt(null);
        $this->manager->flush();
        $jwt = $this->accessJwt();

        foreach ([['POST', '/api/ws/tickets'], ['GET', '/api/playlists/']] as [$method, $path]) {
            $uri = 'https://baander.app' . $path;
            $response = $this->request($jwt, $this->proof->create($method, $uri, $jwt), $uri, $method, 'https://baander.app');

            self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
            $error = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'];
            self::assertSame('email_unverified', $error['details']['reason'] ?? null, $path);
        }
        $profile = $this->request($jwt, $this->proof->create('GET', 'https://baander.app/api/auth/me', $jwt));
        self::assertSame(200, $profile->getStatusCode(), (string) $profile->getContent());
    }

    public function testActualRedisPreservesBindingMismatchAndConsumesATicketOnlyOnce(): void
    {
        $ticket = $this->issueTicket();
        $store = $this->kernel->getContainer()->get('oauth.acceptance.websocket_store');
        self::assertInstanceOf(WebSocketTicketStoreInterface::class, $store);
        // Exercise the adapter itself: policy rejection alone would not prove Lua preserves the record.
        self::assertNull($store->consume($ticket, 'https://foreign.baander.app', '/api/ws'));
        self::assertNull($store->consume($ticket, 'https://baander.app', '/api/other'));
        $identity = $this->redeemer()->redeem($ticket, 'https://baander.app', '/api/ws');
        self::assertNotNull($identity);
        self::assertSame($this->user->getId()->toString(), $identity->userId);
        self::assertSame($this->token->getTokenId(), $identity->accessTokenId);
        self::assertNull($this->redeemer()->redeem($ticket, 'https://baander.app', '/api/ws'));
    }

    public function testActualRedisExpiresTheTicketIndependentlyOfTheApplicationClock(): void
    {
        $ticket = random_bytes(32) |> bin2hex(...);
        $store = $this->kernel->getContainer()->get('oauth.acceptance.websocket_store');
        self::assertInstanceOf(WebSocketTicketStoreInterface::class, $store);
        $store->put($ticket, new StoredWebSocketTicket(
            new WebSocketIdentity($this->user->getId()->toString(), $this->token->getTokenId(), true, []),
            'https://baander.app', '/api/ws', new \DateTimeImmutable('-1 second'),
        ));
        self::assertNull($store->consume($ticket, 'https://baander.app', '/api/ws'));
    }

    /**
     * A guest without an expiry never expires, so its NULL expiry must keep the ticket.
     *
     * @return iterable<string, array{'revoked'|'disabled'|'expired'|'unbound'|'guest-expired'|'guest-unlimited', bool}> the committed change, and whether the ticket still redeems
     */
    public static function ticketAuthorizationChanges(): iterable
    {
        yield 'token revoked' => ['revoked', false];
        yield 'user disabled' => ['disabled', false];
        yield 'token expired' => ['expired', false];
        yield 'proof binding removed' => ['unbound', false];
        yield 'guest expired' => ['guest-expired', false];
        yield 'guest without expiry' => ['guest-unlimited', true];
    }

    /** @param 'revoked'|'disabled'|'expired'|'unbound'|'guest-expired'|'guest-unlimited' $change */
    #[DataProvider('ticketAuthorizationChanges')]
    public function testTicketRedemptionReadsCommittedAuthorizationDespiteStaleManagedEntities(string $change, bool $redeems): void
    {
        $ticket = $this->issueTicket();
        $user = $this->manager->find(UserEntity::class, $this->user->getId());
        self::assertInstanceOf(UserEntity::class, $user);
        self::assertFalse($this->token->isRevoked());
        self::assertFalse($user->isDisabled());
        $external = RecordedConnection::open($this->manager->getConnection()->getParams());
        try {
            match ($change) {
                'revoked' => $external->executeStatement('UPDATE oauth_access_tokens SET revoked=true WHERE token_id=?', [$this->token->getTokenId()]),
                'disabled' => $external->executeStatement('UPDATE users SET disabled=true WHERE id=?', [$this->user->getId()->toString()]),
                'expired' => $external->executeStatement("UPDATE oauth_access_tokens SET expires_at=clock_timestamp() - INTERVAL '1 second' WHERE token_id=?", [$this->token->getTokenId()]),
                'unbound' => $external->executeStatement('UPDATE oauth_access_tokens SET dpop_jkt=NULL WHERE token_id=?', [$this->token->getTokenId()]),
                'guest-expired' => $external->executeStatement("UPDATE users SET guest=true, guest_expires_at=clock_timestamp() - INTERVAL '1 second' WHERE id=?", [$this->user->getId()->toString()]),
                'guest-unlimited' => $external->executeStatement('UPDATE users SET guest=true, guest_expires_at=NULL WHERE id=?', [$this->user->getId()->toString()]),
            };
            self::assertFalse($this->token->isRevoked(), 'The identity map must retain its stale token for this regression.');
            self::assertFalse($user->isDisabled(), 'The identity map must retain its stale account for this regression.');
            self::assertFalse($user->isGuest(), 'The identity map must retain its stale account for this regression.');
            $identity = $this->redeemer()->redeem($ticket, 'https://baander.app', '/api/ws');
            self::assertSame($redeems ? $this->token->getTokenId() : null, $identity?->accessTokenId);
        } finally {
            $external->close();
        }
    }

    public function testTicketAuthorizationRequiresTheTokenOwnerAndCapsExpiry(): void
    {
        $status = $this->kernel->getContainer()->get('oauth.acceptance.websocket_status');
        self::assertInstanceOf(WebSocketTokenStatusInterface::class, $status);
        self::assertNull($status->expiresAt(Uuid::v7()->toString(), $this->token->getTokenId()));
        $this->token->setExpiryDateTime(new \DateTimeImmutable('+8 seconds'));
        $this->manager->flush();
        $jwt = $this->accessJwt();
        $uri = 'https://baander.app/api/ws/tickets';
        $response = $this->request($jwt, $this->proof->create('POST', $uri, $jwt), $uri, 'POST', 'https://baander.app');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertLessThanOrEqual($this->token->getExpiryDateTime()->getTimestamp(), new \DateTimeImmutable($data['expiresAt'])->getTimestamp());
    }

    public function testUnavailableActualRedisCannotRedeemAnIdentity(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $port = substr($address, strrpos($address, ':') + 1);
        fclose($listener);
        $store = new RedisWebSocketTicketStore(new RedisClientFactory('redis://127.0.0.1:' . $port));
        $started = microtime(true);
        try {
            $store->consume(str_repeat('a', 64), 'https://baander.app', '/api/ws');
            self::fail('Unavailable Redis must not supply a ticket identity.');
        } catch (WebSocketTicketUnavailableException) {
            self::assertLessThan(5.0, microtime(true) - $started);
        }
    }

    private function issueTicket(): string
    {
        $jwt = $this->accessJwt();
        $uri = 'https://baander.app/api/ws/tickets';
        $response = $this->request($jwt, $this->proof->create('POST', $uri, $jwt), $uri, 'POST', 'https://baander.app');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['ticket'];
    }

    private function redeemer(): WebSocketTicketRedeemerInterface
    {
        $redeemer = $this->kernel->getContainer()->get('oauth.acceptance.websocket_redeemer');
        self::assertInstanceOf(WebSocketTicketRedeemerInterface::class, $redeemer);

        return $redeemer;
    }

    private function accessJwt(string $audience = 'https://baander.app', ?string $subject = null): string
    {
        return $this->key->token($this->token, $audience, [
            'sub' => $subject ?? $this->user->getPublicId()->toString(),
            'client_id' => $this->client->getIdentifier(),
            'scopes' => ['profile'],
            'exp' => time() + 3600,
            'cnf' => ['jkt' => $this->proof->thumbprint()],
        ]);
    }

    private function request(string $jwt, ?string $proof, string $uri = 'https://baander.app/api/auth/me', string $method = 'GET', ?string $origin = null): Response
    {
        $request = Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":"Changed by request"}');
        $request->headers->set('Authorization', 'DPoP ' . $jwt);
        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }
        if ($proof !== null) {
            $request->headers->set('DPoP', $proof);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /** Releases what a request took from the service pools, as the web server does when its coroutine ends. */
    private function releasePooledServices(): void
    {
        $pools = $this->kernel->getContainer()->get('oauth.acceptance.service_pools');
        self::assertInstanceOf(ServicePoolContainer::class, $pools);
        $swoole = $this->kernel->getContainer()->get('oauth.acceptance.swoole');
        self::assertInstanceOf(Swoole::class, $swoole);

        $pools->releaseFromCoroutine($swoole->getCoroutineId());
    }
}
